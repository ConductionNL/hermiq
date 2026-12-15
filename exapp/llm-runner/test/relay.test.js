/**
 * Unit tests for the loopback token relay of pooled CLI processes
 * (persistent-llm-process D0.1 option (a)): between turns a process has no
 * authority; inside a turn its egress CONNECTs carry the CURRENT turn's run token
 * and its MCP requests the CURRENT turn's bearer; the process's own secret never
 * reaches upstream; ending a turn closes what was opened under it.
 *
 * Run: `node --test test/relay.test.js`.
 *
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @copyright 2026 Conduction B.V.
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */

'use strict'

const test = require('node:test')
const assert = require('node:assert')
const http = require('http')
const net = require('net')

const { createRelay } = require('../src/relay')

/**
 * Listen on an ephemeral loopback port.
 *
 * @param {net.Server} server The server.
 * @returns {Promise<number>} The port.
 */
function listen(server) {
	return new Promise((resolve) =>
		server.listen(0, '127.0.0.1', () => resolve(server.address().port)),
	)
}

/**
 * A fake egress proxy: records the Proxy-Authorization of every CONNECT and
 * absolute-form request, tunnels CONNECTs to an echo server.
 *
 * @returns {Promise<object>} `{port, seen, close}`.
 */
async function fakeEgress(echoPort, mcpPort) {
	const seen = []
	const server = http.createServer((req, res) => {
		seen.push({
			kind: 'forward',
			url: req.url,
			auth: req.headers['proxy-authorization'],
		})
		const target = new URL(req.url)
		const upstream = http.request(
			{
				hostname: '127.0.0.1',
				port: mcpPort,
				path: target.pathname,
				method: req.method,
				headers: req.headers,
			},
			(up) => {
				res.writeHead(up.statusCode, up.headers)
				up.pipe(res)
			},
		)
		req.pipe(upstream)
	})
	server.on('connect', (req, socket) => {
		seen.push({
			kind: 'connect',
			url: req.url,
			auth: req.headers['proxy-authorization'],
		})
		const upstream = net.connect(echoPort, '127.0.0.1', () => {
			socket.write('HTTP/1.1 200 Connection Established\r\n\r\n')
			upstream.pipe(socket)
			socket.pipe(upstream)
		})
		upstream.on('error', () => socket.destroy())
		socket.on('error', () => upstream.destroy())
	})
	const port = await listen(server)
	return { port, seen, close: () => server.close() }
}

/**
 * A fake MCP endpoint: records each request's Authorization and answers JSON.
 *
 * @returns {Promise<object>} `{port, seen, close}`.
 */
async function fakeMcp() {
	const seen = []
	const server = http.createServer((req, res) => {
		let body = ''
		req.on('data', (c) => {
			body += c
		})
		req.on('end', () => {
			seen.push({
				auth: req.headers.authorization,
				ocs: req.headers['ocs-apirequest'],
				session: req.headers['mcp-session-id'],
				body,
			})
			res.writeHead(200, {
				'content-type': 'application/json',
				'mcp-session-id': 'sess-1',
			})
			res.end(JSON.stringify({ jsonrpc: '2.0', id: 1, result: { ok: true } }))
		})
	})
	const port = await listen(server)
	return { port, seen, close: () => server.close() }
}

/**
 * An echo TCP server.
 *
 * @returns {Promise<object>} `{port, close}`.
 */
async function echoServer() {
	const server = net.createServer((socket) => socket.pipe(socket))
	const port = await listen(server)
	return { port, close: () => server.close() }
}

/**
 * Send a CONNECT to the relay as the CLI would, with a proxy URL's credentials.
 *
 * @param {number} port The relay port.
 * @param {string} user The process id.
 * @param {string} secret The process secret.
 * @returns {Promise<{status: number, socket: net.Socket}>} The answer and the socket.
 */
function connectThrough(port, user, secret) {
	return new Promise((resolve, reject) => {
		const req = http.request({
			host: '127.0.0.1',
			port,
			method: 'CONNECT',
			path: 'api.anthropic.com:443',
			headers: {
				'proxy-authorization': `Basic ${Buffer.from(`${user}:${secret}`).toString('base64')}`,
			},
		})
		req.on('connect', (res, socket) =>
			resolve({ status: res.statusCode, socket }),
		)
		req.on('response', (res) =>
			resolve({ status: res.statusCode, socket: null }),
		)
		req.on('error', reject)
		req.end()
	})
}

/**
 * POST a JSON-RPC body to the relay's MCP address as the CLI would.
 *
 * @param {string} mcpUrl The relay MCP URL.
 * @param {string} secret The bearer the CLI was given.
 * @param {object} [extraHeaders] More headers.
 * @returns {Promise<{status: number, body: string, headers: object}>} The answer.
 */
function postMcp(mcpUrl, secret, extraHeaders = {}) {
	return new Promise((resolve, reject) => {
		const target = new URL(mcpUrl)
		const body = JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/list' })
		const req = http.request(
			{
				hostname: target.hostname,
				port: target.port,
				path: target.pathname,
				method: 'POST',
				headers: {
					authorization: `Bearer ${secret}`,
					'content-type': 'application/json',
					'content-length': Buffer.byteLength(body),
					...extraHeaders,
				},
			},
			(res) => {
				let text = ''
				res.on('data', (c) => {
					text += c
				})
				res.on('end', () =>
					resolve({
						status: res.statusCode,
						body: text,
						headers: res.headers,
					}),
				)
			},
		)
		req.on('error', reject)
		req.end(body)
	})
}

test('between turns a pooled process has no egress: CONNECT is refused 407', async () => {
	const relay = createRelay({ egressAuthority: '127.0.0.1:1' })
	const port = await relay.start()
	const reg = relay.register()
	const out = await connectThrough(port, reg.id, reg.secret)
	assert.strictEqual(out.status, 407)
	await relay.stop()
})

test("a CONNECT inside a turn reaches the egress proxy with the CURRENT turn's run token", async () => {
	const echo = await echoServer()
	const egress = await fakeEgress(echo.port, 0)
	const relay = createRelay({ egressAuthority: `127.0.0.1:${egress.port}` })
	const port = await relay.start()
	const reg = relay.register()

	relay.beginTurn(reg.id, { runToken: 'TURN-1', mcpServer: null })
	const first = await connectThrough(port, reg.id, reg.secret)
	assert.strictEqual(first.status, 200)
	const echoed = await new Promise((resolve) => {
		first.socket.once('data', (d) => resolve(d.toString()))
		first.socket.write('ping')
	})
	assert.strictEqual(echoed, 'ping')
	assert.strictEqual(
		egress.seen[0].auth,
		`Basic ${Buffer.from('run:TURN-1').toString('base64')}`,
	)
	assert.strictEqual(egress.seen[0].url, 'api.anthropic.com:443')

	// Ending the turn closes the tunnel opened under it.
	const closed = new Promise((resolve) => first.socket.once('close', resolve))
	relay.endTurn(reg.id)
	await closed

	relay.beginTurn(reg.id, { runToken: 'TURN-2', mcpServer: null })
	const second = await connectThrough(port, reg.id, reg.secret)
	assert.strictEqual(second.status, 200)
	assert.strictEqual(
		egress.seen[1].auth,
		`Basic ${Buffer.from('run:TURN-2').toString('base64')}`,
	)
	second.socket.destroy()

	await relay.stop()
	egress.close()
	echo.close()
})

test("a wrong or unknown process secret is refused, and never selects another process's turn", async () => {
	const relay = createRelay({ egressAuthority: '127.0.0.1:1' })
	const port = await relay.start()
	const reg = relay.register()
	relay.beginTurn(reg.id, { runToken: 'TURN-1', mcpServer: null })
	assert.strictEqual((await connectThrough(port, reg.id, 'wrong')).status, 407)
	assert.strictEqual(
		(await connectThrough(port, 'unknown', reg.secret)).status,
		407,
	)
	assert.strictEqual((await postMcp(reg.mcpUrl, 'wrong')).status, 401)
	await relay.stop()
})

test("MCP requests carry the current turn's bearer upstream, never the process secret", async () => {
	const mcp = await fakeMcp()
	const relay = createRelay({ egressAuthority: '' })
	await relay.start()
	const reg = relay.register()
	const server = (token) => ({
		url: `http://127.0.0.1:${mcp.port}/apps/hermiq/mcp/run`,
		headers: { Authorization: `Bearer ${token}`, 'OCS-APIRequest': 'true' },
	})

	assert.strictEqual(
		(await postMcp(reg.mcpUrl, reg.secret)).status,
		401,
		'No turn: no authority.',
	)
	assert.strictEqual(mcp.seen.length, 0)

	relay.beginTurn(reg.id, { runToken: 'T1', mcpServer: server('T1') })
	const first = await postMcp(reg.mcpUrl, reg.secret, {
		'mcp-session-id': 'sess-0',
	})
	assert.strictEqual(first.status, 200)
	assert.strictEqual(first.headers['mcp-session-id'], 'sess-1')
	assert.deepStrictEqual(JSON.parse(first.body).result, { ok: true })
	relay.endTurn(reg.id)

	relay.beginTurn(reg.id, { runToken: 'T2', mcpServer: server('T2') })
	await postMcp(reg.mcpUrl, reg.secret)
	relay.endTurn(reg.id)

	assert.deepStrictEqual(
		mcp.seen.map((s) => s.auth),
		['Bearer T1', 'Bearer T2'],
	)
	assert.strictEqual(mcp.seen[0].ocs, 'true')
	assert.strictEqual(mcp.seen[0].session, 'sess-0')
	assert.ok(mcp.seen.every((s) => !s.auth.includes(reg.secret)))
	assert.strictEqual(
		(await postMcp(reg.mcpUrl, reg.secret)).status,
		401,
		'After the turn: no authority again.',
	)

	await relay.stop()
	mcp.close()
})

test("MCP over plain HTTP goes out through the egress proxy with the turn's run token", async () => {
	const mcp = await fakeMcp()
	const egress = await fakeEgress(0, mcp.port)
	const relay = createRelay({ egressAuthority: `127.0.0.1:${egress.port}` })
	await relay.start()
	const reg = relay.register()
	relay.beginTurn(reg.id, {
		runToken: 'T9',
		mcpServer: {
			url: 'http://nextcloud/apps/hermiq/mcp/run',
			headers: { Authorization: 'Bearer T9' },
		},
	})

	const out = await postMcp(reg.mcpUrl, reg.secret)
	assert.strictEqual(out.status, 200)
	assert.deepStrictEqual(egress.seen[0], {
		kind: 'forward',
		url: 'http://nextcloud/apps/hermiq/mcp/run',
		auth: `Basic ${Buffer.from('run:T9').toString('base64')}`,
	})
	assert.strictEqual(mcp.seen[0].auth, 'Bearer T9')

	await relay.stop()
	egress.close()
	mcp.close()
})

test('an unregistered process loses everything at once', async () => {
	const relay = createRelay({ egressAuthority: '' })
	await relay.start()
	const reg = relay.register()
	relay.beginTurn(reg.id, {
		runToken: 'T1',
		mcpServer: { url: 'http://127.0.0.1:1/x', headers: {} },
	})
	assert.strictEqual(relay.hasTurn(reg.id), true)
	relay.unregister(reg.id)
	assert.strictEqual(relay.hasTurn(reg.id), false)
	assert.strictEqual((await postMcp(reg.mcpUrl, reg.secret)).status, 401)
	await relay.stop()
})

test('the relay listens on loopback only and answers 404 off the MCP path', async () => {
	const relay = createRelay({ egressAuthority: '' })
	const port = await relay.start()
	const reg = relay.register()
	assert.match(
		reg.proxyUrl,
		new RegExp(`^http://${reg.id}:[0-9a-f]{64}@127\\.0\\.0\\.1:${port}$`),
	)
	assert.strictEqual(reg.mcpUrl, `http://127.0.0.1:${port}/mcp/${reg.id}`)
	const status = await new Promise((resolve) => {
		http.get({ host: '127.0.0.1', port, path: '/elsewhere' }, (res) => {
			res.resume()
			resolve(res.statusCode)
		})
	})
	assert.strictEqual(status, 404)
	await relay.stop()
})

test('without an egress proxy (legacy jail) a turn alone authorises a direct tunnel', async () => {
	const echo = await echoServer()
	const relay = createRelay({ egressAuthority: '' })
	const port = await relay.start()
	const reg = relay.register()
	assert.strictEqual(
		(await connectThrough(port, reg.id, reg.secret)).status,
		407,
		'Still nothing between turns.',
	)
	relay.beginTurn(reg.id, { runToken: '', mcpServer: null })
	const out = await new Promise((resolve, reject) => {
		const req = http.request({
			host: '127.0.0.1',
			port,
			method: 'CONNECT',
			path: `127.0.0.1:${echo.port}`,
			headers: {
				'proxy-authorization': `Basic ${Buffer.from(`${reg.id}:${reg.secret}`).toString('base64')}`,
			},
		})
		req.on('connect', (res, socket) =>
			resolve({ status: res.statusCode, socket }),
		)
		req.on('error', reject)
		req.end()
	})
	assert.strictEqual(out.status, 200)
	out.socket.destroy()
	await relay.stop()
	echo.close()
})

/**
 * The loopback token relay of pooled CLI processes (persistent-llm-process D0.1).
 *
 * A pooled `claude` process reads its `--mcp-config` and its proxy environment
 * ONCE, at startup. Decided 29 Nov 2026 (FINISH-ORDER.md DECISIONS, D0.1 option
 * (a)): every turn still mints a fresh run token with the default lifetime and
 * consumes it when the turn ends; no token lifetime is widened for the pool. So a
 * pooled process must never hold a token of its own. Instead it is given two
 * loopback addresses with a process-local secret:
 *
 *   - its proxy (`HTTPS_PROXY=http://<id>:<secret>@127.0.0.1:<port>`): every
 *     CONNECT is forwarded to the governed egress proxy with the CURRENT turn's
 *     run token as `Proxy-Authorization`;
 *   - its MCP server (`http://127.0.0.1:<port>/mcp/<id>`, `Authorization: Bearer
 *     <secret>`): every request is forwarded to Hermiq's governed MCP endpoint
 *     with the CURRENT turn's MCP headers (the fresh bearer token).
 *
 * Between turns a process has no current turn, so both answer 407/401: a pooled
 * process outside a turn has no authority at all. When a turn ends, every
 * connection the process opened through the relay is closed, so no tunnel
 * authorised by a consumed token outlives its turn.
 *
 * The secret is local to one process and authorises nothing by itself: it only
 * selects which process's current turn the relay acts for. The relay listens on
 * 127.0.0.1 only. The relay's own outbound traffic still goes through the egress
 * proxy, so the proxy stays the container's only route out.
 *
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @copyright 2026 Conduction B.V.
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */

'use strict'

const crypto = require('crypto')
const http = require('http')
const https = require('https')
const net = require('net')
const tls = require('tls')

// Headers the relay forwards from the CLI's MCP request to the upstream endpoint.
// Authorization is NOT among them: the upstream always gets the current turn's.
const FORWARDED_REQUEST_HEADERS = [
	'accept',
	'content-type',
	'mcp-session-id',
	'mcp-protocol-version',
	'last-event-id',
]

// Hop-by-hop headers never copied onto the CLI's response.
const HOP_BY_HOP = [
	'connection',
	'keep-alive',
	'transfer-encoding',
	'proxy-authenticate',
	'upgrade',
]

/**
 * Create a relay.
 *
 * @param {object} [options] Options.
 * @param {string} [options.egressAuthority] The egress proxy's `host:port`; '' connects directly (legacy jail).
 * @returns {object} The relay: `start()`, `register()`, `beginTurn()`, `endTurn()`, `unregister()`, `stop()`.
 */
function createRelay(options = {}) {
	const egressAuthority = (options.egressAuthority || '').trim()
	const processes = new Map()
	let server = null
	let port = 0

	/**
	 * Start listening on an ephemeral loopback port (idempotent).
	 *
	 * @returns {Promise<number>} The port.
	 */
	function start() {
		if (server !== null) {
			return Promise.resolve(port)
		}
		server = http.createServer((req, res) => handleRequest(req, res))
		server.on('connect', (req, socket, head) => handleConnect(req, socket, head))
		return new Promise((resolve, reject) => {
			server.once('error', reject)
			server.listen(0, '127.0.0.1', () => {
				port = server.address().port
				resolve(port)
			})
		})
	}

	/**
	 * Register a pooled process: its id and secret, and the addresses its CLI is given.
	 *
	 * @returns {{id: string, secret: string, proxyUrl: string, mcpUrl: string}} The registration.
	 */
	function register() {
		const id = crypto.randomBytes(12).toString('hex')
		const secret = crypto.randomBytes(32).toString('hex')
		processes.set(id, { secret, turn: null, sockets: new Set() })
		return {
			id,
			secret,
			proxyUrl: `http://${id}:${secret}@127.0.0.1:${port}`,
			mcpUrl: `http://127.0.0.1:${port}/mcp/${id}`,
		}
	}

	/**
	 * Hand a process the current turn's authority.
	 *
	 * @param {string} id The process id.
	 * @param {object} turn `{runToken, mcpServer}`: the turn's run token and its MCP server entry ({url, headers}).
	 * @returns {void}
	 */
	function beginTurn(id, turn) {
		const entry = processes.get(id)
		if (entry) {
			entry.turn = {
				runToken: typeof turn.runToken === 'string' ? turn.runToken : '',
				mcpServer: turn.mcpServer || null,
			}
		}
	}

	/**
	 * Withdraw the current turn's authority and close every connection opened under it.
	 *
	 * @param {string} id The process id.
	 * @returns {void}
	 */
	function endTurn(id) {
		const entry = processes.get(id)
		if (!entry) {
			return
		}
		entry.turn = null
		for (const socket of entry.sockets) {
			socket.destroy()
		}
		entry.sockets.clear()
	}

	/**
	 * Forget a process (it was reaped).
	 *
	 * @param {string} id The process id.
	 * @returns {void}
	 */
	function unregister(id) {
		endTurn(id)
		processes.delete(id)
	}

	/**
	 * Whether a process currently holds a turn's authority.
	 *
	 * @param {string} id The process id.
	 * @returns {boolean} True inside a turn.
	 */
	function hasTurn(id) {
		const entry = processes.get(id)
		return Boolean(entry && entry.turn)
	}

	/**
	 * Stop listening and forget every process.
	 *
	 * @returns {Promise<void>}
	 */
	function stop() {
		for (const id of [...processes.keys()]) {
			unregister(id)
		}
		if (server === null) {
			return Promise.resolve()
		}
		const closing = server
		server = null
		return new Promise((resolve) => closing.close(() => resolve()))
	}

	/**
	 * The process a credential pair names, when the secret matches.
	 *
	 * @param {string} id The claimed process id.
	 * @param {string} secret The presented secret.
	 * @returns {object|null} The process entry.
	 */
	function authenticate(id, secret) {
		const entry = processes.get(id)
		if (!entry || typeof secret !== 'string') {
			return null
		}
		const a = Buffer.from(entry.secret)
		const b = Buffer.from(secret)
		if (a.length !== b.length || !crypto.timingSafeEqual(a, b)) {
			return null
		}
		return entry
	}

	/**
	 * Handle a CONNECT from a pooled CLI: tunnel through the egress proxy with the current turn's token.
	 *
	 * @param {http.IncomingMessage} req The CONNECT request.
	 * @param {net.Socket} socket The client socket.
	 * @param {Buffer} head Bytes after the request head.
	 * @returns {void}
	 */
	function handleConnect(req, socket, head) {
		const entry = tunnelEntry(req)
		if (entry === null) {
			socket.end(
				'HTTP/1.1 407 Proxy Authentication Required\r\nProxy-Authenticate: Basic\r\nContent-Length: 0\r\n\r\n',
			)
			return
		}
		track(entry, socket)
		socket.on('error', () => socket.destroy())
		openTunnel(req.url, entry.turn.runToken)
			.then((upstream) => {
				track(entry, upstream)
				splice(socket, upstream, head)
			})
			.catch((err) => {
				socket.end(
					`HTTP/1.1 ${err.status || 502} Bad Gateway\r\nContent-Length: 0\r\n\r\n`,
				)
			})
	}

	/**
	 * The process a CONNECT may tunnel for: its credentials match and it is inside a turn.
	 *
	 * With an egress proxy every tunnel also needs the turn's run token; without one
	 * (the legacy iptables jail) the turn alone authorises a direct connection.
	 *
	 * @param {http.IncomingMessage} req The CONNECT request.
	 * @returns {object|null} The process entry, or null to refuse 407.
	 */
	function tunnelEntry(req) {
		const credentials = basicCredentials(req.headers['proxy-authorization'])
		const entry = authenticate(credentials[0], credentials[1])
		if (entry === null || entry.turn === null) {
			return null
		}
		if (egressAuthority !== '' && entry.turn.runToken === '') {
			return null
		}
		return entry
	}

	/**
	 * Handle an HTTP request from a pooled CLI: its MCP traffic.
	 *
	 * The CLI reaches `http://127.0.0.1:<port>/mcp/<id>` either directly or, because
	 * its HTTP_PROXY is this relay, as an absolute-form proxy request; both arrive here.
	 *
	 * @param {http.IncomingMessage} req The request.
	 * @param {http.ServerResponse} res The response.
	 * @returns {void}
	 */
	function handleRequest(req, res) {
		const id = mcpProcessId(req.url)
		if (id === null) {
			sendStatus(res, 404)
			return
		}
		const entry = authenticate(id, bearer(req.headers.authorization))
		// Between turns the process has no authority: refuse, never replay an old token.
		if (entry === null || !hasMcpTurn(entry)) {
			sendStatus(res, 401)
			return
		}
		track(entry, req.socket)
		forwardMcp(req, res, entry.turn)
	}

	/**
	 * Forward one MCP request upstream with the current turn's headers, streaming both ways.
	 *
	 * @param {http.IncomingMessage} req The CLI's request.
	 * @param {http.ServerResponse} res The CLI's response.
	 * @param {object} turn The current turn.
	 * @returns {void}
	 */
	function forwardMcp(req, res, turn) {
		const target = new URL(turn.mcpServer.url)
		const headers = { ...(turn.mcpServer.headers || {}) }
		for (const name of FORWARDED_REQUEST_HEADERS) {
			if (typeof req.headers[name] === 'string') {
				headers[name] = req.headers[name]
			}
		}
		if (typeof req.headers['content-length'] === 'string') {
			headers['content-length'] = req.headers['content-length']
		}

		upstreamRequest(target, { method: req.method, headers }, turn.runToken)
			.then((upstreamReq) => {
				upstreamReq.on('response', (upstreamRes) => {
					const out = {}
					for (const [name, value] of Object.entries(
						upstreamRes.headers,
					)) {
						if (!HOP_BY_HOP.includes(name)) {
							out[name] = value
						}
					}
					res.writeHead(upstreamRes.statusCode || 502, out)
					upstreamRes.pipe(res)
				})
				upstreamReq.on('error', () => sendStatus(res, 502))
				req.pipe(upstreamReq)
			})
			.catch(() => sendStatus(res, 502))
	}

	/**
	 * Open an outbound request to the MCP endpoint, through the egress proxy when one is set.
	 *
	 * @param {URL} target The upstream URL.
	 * @param {object} requestOptions `{method, headers}`.
	 * @param {string} runToken The current turn's run token (egress identity).
	 * @returns {Promise<http.ClientRequest>} The request, not yet ended.
	 */
	function upstreamRequest(target, requestOptions, runToken) {
		const secure = target.protocol === 'https:'
		const targetPort = Number(target.port || defaultPort(secure))
		const base = {
			method: requestOptions.method,
			headers: { ...requestOptions.headers, host: target.host },
		}

		if (egressAuthority === '') {
			return Promise.resolve(directRequest(target, targetPort, base))
		}

		if (!secure) {
			// Plain HTTP through a forward proxy: absolute-form, identity in Proxy-Authorization.
			const [proxyHost, proxyPort] = splitAuthority(egressAuthority)
			return Promise.resolve(
				http.request({
					...base,
					hostname: proxyHost,
					port: proxyPort,
					path: target.href,
					headers: {
						...base.headers,
						'proxy-authorization': proxyAuthorization(runToken),
					},
				}),
			)
		}

		return openTunnel(`${target.hostname}:${targetPort}`, runToken).then(
			(socket) =>
				https.request({
					...base,
					hostname: target.hostname,
					port: targetPort,
					path: target.pathname + target.search,
					createConnection: () =>
						tls.connect({ socket, servername: target.hostname }),
				}),
		)
	}

	/**
	 * Open a raw tunnel to `host:port`: a CONNECT through the egress proxy, or a direct connection.
	 *
	 * @param {string} authority The destination `host:port`.
	 * @param {string} runToken The current turn's run token.
	 * @returns {Promise<net.Socket>} The connected socket.
	 */
	function openTunnel(authority, runToken) {
		const [host, destPort] = splitAuthority(authority)
		if (egressAuthority === '') {
			return connectSocket(host, destPort)
		}
		const [proxyHost, proxyPort] = splitAuthority(egressAuthority)
		return connectSocket(proxyHost, proxyPort).then(
			(socket) =>
				new Promise((resolve, reject) => {
					let buffered = Buffer.alloc(0)
					const onData = (chunk) => {
						buffered = Buffer.concat([buffered, chunk])
						const end = buffered.indexOf('\r\n\r\n')
						if (end === -1) {
							return
						}
						socket.removeListener('data', onData)
						const status = Number(
							(/^HTTP\/1\.[01] (\d{3})/.exec(
								buffered.toString('latin1'),
							) || [])[1] || 502,
						)
						if (status !== 200) {
							socket.destroy()
							reject(
								Object.assign(
									new Error(`egress proxy answered ${status}`),
									{ status },
								),
							)
							return
						}
						const rest = buffered.subarray(end + 4)
						if (rest.length > 0) {
							socket.unshift(rest)
						}
						resolve(socket)
					}
					socket.on('data', onData)
					socket.once('error', reject)
					socket.write(
						`CONNECT ${host}:${destPort} HTTP/1.1\r\nHost: ${host}:${destPort}\r\n`
							+ `Proxy-Authorization: ${proxyAuthorization(runToken)}\r\n\r\n`,
					)
				}),
		)
	}

	return {
		start,
		register,
		beginTurn,
		endTurn,
		unregister,
		hasTurn,
		stop,
		port: () => port,
	}
}

/**
 * Answer a CONNECT as established and join the client to its upstream tunnel.
 *
 * @param {net.Socket} client The CLI's socket.
 * @param {net.Socket} upstream The tunnel.
 * @param {Buffer} head Bytes the client sent after its request head.
 * @returns {void}
 */
function splice(client, upstream, head) {
	upstream.on('error', () => client.destroy())
	client.write('HTTP/1.1 200 Connection Established\r\n\r\n')
	if (head && head.length > 0) {
		upstream.write(head)
	}
	upstream.pipe(client).on('error', () => upstream.destroy())
	client.pipe(upstream)
}

/**
 * The process id of a relay MCP URL (origin-form or absolute-form), or null.
 *
 * @param {string|undefined} url The request URL.
 * @returns {string|null} The id.
 */
function mcpProcessId(url) {
	const match = /^(?:http:\/\/[^/]+)?\/mcp\/([0-9a-f]+)(?:[/?].*)?$/.exec(
		url || '',
	)
	return match === null ? null : match[1]
}

/**
 * Whether a process is inside a turn that carries an MCP server.
 *
 * @param {object} entry The process entry.
 * @returns {boolean} True when its MCP requests may be forwarded.
 */
function hasMcpTurn(entry) {
	const server = entry.turn && entry.turn.mcpServer
	return Boolean(server) && typeof server.url === 'string'
}

/**
 * The default port of a scheme.
 *
 * @param {boolean} secure Whether the scheme is https.
 * @returns {number} 443 or 80.
 */
function defaultPort(secure) {
	return secure ? 443 : 80
}

/**
 * A request straight to the target (no egress proxy: the legacy iptables jail).
 *
 * @param {URL} target The upstream URL.
 * @param {number} port The target port.
 * @param {object} base `{method, headers}`.
 * @returns {http.ClientRequest} The request, not yet ended.
 */
function directRequest(target, port, base) {
	const client = target.protocol === 'https:' ? https : http
	return client.request({
		...base,
		hostname: target.hostname,
		port,
		path: target.pathname + target.search,
	})
}

/**
 * Track a socket under a process so endTurn() can close it.
 *
 * @param {object} entry The process entry.
 * @param {net.Socket} socket The socket.
 * @returns {void}
 */
function track(entry, socket) {
	entry.sockets.add(socket)
	socket.once('close', () => entry.sockets.delete(socket))
}

/**
 * Connect a TCP socket.
 *
 * @param {string} host The host.
 * @param {number} port The port.
 * @returns {Promise<net.Socket>} The connected socket.
 */
function connectSocket(host, port) {
	return new Promise((resolve, reject) => {
		const socket = net.connect({ host, port }, () => {
			socket.removeListener('error', reject)
			resolve(socket)
		})
		socket.once('error', reject)
	})
}

/**
 * The `Proxy-Authorization` value carrying a run token, as the egress proxy reads it.
 *
 * @param {string} runToken The run token.
 * @returns {string} The header value.
 */
function proxyAuthorization(runToken) {
	return `Basic ${Buffer.from(`run:${runToken}`).toString('base64')}`
}

/**
 * Split `host:port` (the port defaults to 443).
 *
 * @param {string} authority The authority.
 * @returns {[string, number]} Host and port.
 */
function splitAuthority(authority) {
	const index = authority.lastIndexOf(':')
	if (index === -1) {
		return [authority, 443]
	}
	return [authority.slice(0, index), Number(authority.slice(index + 1))]
}

/**
 * The user and password of a Basic credential header.
 *
 * @param {string|undefined} header The header value.
 * @returns {[string, string]} User and password ('' when absent).
 */
function basicCredentials(header) {
	if (typeof header !== 'string' || !/^basic /i.test(header)) {
		return ['', '']
	}
	const decoded = Buffer.from(header.slice(6).trim(), 'base64').toString('utf8')
	const index = decoded.indexOf(':')
	if (index === -1) {
		return [decoded, '']
	}
	return [decoded.slice(0, index), decodeURIComponent(decoded.slice(index + 1))]
}

/**
 * The token of a Bearer authorization header.
 *
 * @param {string|undefined} header The header value.
 * @returns {string} The token, or ''.
 */
function bearer(header) {
	if (typeof header !== 'string' || !/^bearer /i.test(header)) {
		return ''
	}
	return header.slice(7).trim()
}

/**
 * Answer with a bare status.
 *
 * @param {http.ServerResponse} res The response.
 * @param {number} status The status.
 * @returns {void}
 */
function sendStatus(res, status) {
	if (res.headersSent) {
		res.destroy()
		return
	}
	res.writeHead(status, { 'content-length': '0' })
	res.end()
}

module.exports = { createRelay, basicCredentials, proxyAuthorization }

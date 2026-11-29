/**
 * Per-turn token relay for a pooled CLI process (persistent-llm-process D0.1).
 *
 * A pooled `claude` reads `--mcp-config` and its proxy environment ONCE, at
 * startup. The run token, however, is minted per run and consumed when the run
 * ends (FINISH-ORDER DECISIONS 29 Nov: option (a), token semantics unchanged).
 * So the pooled process is never given a run token at all. It is pointed at
 * two loopback endpoints owned by this relay instead:
 *
 *   - an MCP endpoint: every request is forwarded to Hermiq's governed MCP URL
 *     with the CURRENT turn's `Authorization: Bearer <run token>`;
 *   - a CONNECT proxy: every tunnel is opened through the governed egress proxy
 *     with the CURRENT turn's token as `Proxy-Authorization`.
 *
 * The process authenticates to the relay with a random per-process secret that
 * is worth nothing outside this container. Between turns the relay holds no
 * token and refuses every request (503), and at the end of each turn it closes
 * every tunnel it opened, so no connection authorised by one turn's token
 * carries the next turn's traffic. Each turn therefore re-handshakes with its
 * own fresh token, exactly as a one-shot process would, while the ~4 s session
 * init is paid once.
 *
 * Hermiq's MCP endpoint keys nothing on `Mcp-Session-Id` (it is a digest of the
 * token and never checked on later calls), so the session the CLI opened on its
 * first turn keeps working when the relay swaps the bearer underneath it.
 *
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @copyright 2026 Conduction B.V.
 */

'use strict'

const crypto = require('crypto')
const http = require('http')
const https = require('https')
const net = require('net')

/**
 * Constant-time comparison of two strings.
 *
 * @param {string} a First value.
 * @param {string} b Second value.
 * @returns {boolean} Whether they are equal.
 */
function safeEqual(a, b) {
	const left = Buffer.from(String(a || ''), 'utf8')
	const right = Buffer.from(String(b || ''), 'utf8')
	if (left.length !== right.length) {
		return false
	}
	return crypto.timingSafeEqual(left, right)
}

/**
 * The first governed MCP server entry of a config, or null.
 *
 * @param {object} mcpConfig `{mcpServers: {name: {url, headers}}}`.
 * @returns {{name: string, url: string}|null} The entry's name and upstream URL.
 */
function firstServer(mcpConfig) {
	const servers = (mcpConfig && mcpConfig.mcpServers) || {}
	for (const [name, server] of Object.entries(servers)) {
		if (server && typeof server.url === 'string' && server.url !== '') {
			return { name, url: server.url }
		}
	}
	return null
}

/**
 * The bearer token a turn's MCP config carries for its first server, or ''.
 *
 * @param {object} mcpConfig The turn's governed MCP config.
 * @returns {string} The run token.
 */
function bearerOf(mcpConfig) {
	const servers = (mcpConfig && mcpConfig.mcpServers) || {}
	for (const server of Object.values(servers)) {
		const auth = server && server.headers && server.headers.Authorization
		if (typeof auth === 'string' && auth.startsWith('Bearer ')) {
			return auth.slice(7).trim()
		}
	}
	return ''
}

/**
 * Create a relay for one pooled process.
 *
 * @param {object} options Options.
 * @param {object|null} options.mcpConfig The first turn's governed MCP config, or null for a text-only process.
 * @param {string} options.egressAuthority The egress proxy's `host:port`, '' when there is none.
 * @param {Function} [options.log] Logger `(level, message)`; never given a token.
 * @returns {object} The relay: `start()`, `beginTurn()`, `endTurn()`, `close()`, `childMcpConfig()`, `childProxyEnv()`.
 */
function createRelay({ mcpConfig, egressAuthority, log }) {
	const secret = crypto.randomBytes(32).toString('hex')
	const upstream = firstServer(mcpConfig)
	const say = typeof log === 'function' ? log : () => {}
	const state = {
		token: '',
		tunnels: new Set(),
		requests: new Set(),
		server: null,
		port: 0,
	}

	/**
	 * Refuse a request with a status and a short JSON reason.
	 *
	 * @param {http.ServerResponse} res The response.
	 * @param {number} status The status.
	 * @param {string} reason The reason.
	 * @returns {void}
	 */
	function refuse(res, status, reason) {
		res.writeHead(status, { 'Content-Type': 'application/json' })
		res.end(JSON.stringify({ error: reason }))
	}

	/**
	 * Forward one MCP request upstream with the current turn's bearer.
	 *
	 * @param {http.IncomingMessage} req The CLI's request.
	 * @param {http.ServerResponse} res The response to the CLI.
	 * @returns {void}
	 */
	function forwardMcp(req, res) {
		if (!safeEqual(req.headers.authorization, `Bearer ${secret}`)) {
			refuse(res, 401, 'relay secret mismatch')
			return
		}
		if (upstream === null) {
			refuse(res, 404, 'no governed MCP server')
			return
		}
		if (state.token === '') {
			// Between turns no run token exists; nothing may reach Hermiq.
			refuse(res, 503, 'no turn in progress')
			return
		}
		const target = new URL(upstream.url)
		const headers = { ...req.headers, host: target.host, authorization: `Bearer ${state.token}` }
		delete headers['proxy-authorization']
		const transport = target.protocol === 'https:' ? https : http
		const outbound = transport.request(target, { method: req.method, headers }, (answer) => {
			res.writeHead(answer.statusCode || 502, answer.headers)
			answer.pipe(res)
		})
		state.requests.add(outbound)
		outbound.on('close', () => state.requests.delete(outbound))
		outbound.on('error', (err) => {
			say('warn', `relay mcp upstream error: ${err.message}`)
			if (!res.headersSent) {
				refuse(res, 502, 'upstream unreachable')
				return
			}
			res.destroy()
		})
		req.pipe(outbound)
	}

	/**
	 * Open one CONNECT tunnel through the egress proxy with the current turn's token.
	 *
	 * @param {http.IncomingMessage} req The CONNECT request.
	 * @param {net.Socket} socket The CLI's socket.
	 * @param {Buffer} head Bytes already read past the request.
	 * @returns {void}
	 */
	function tunnel(req, socket, head) {
		const presented = String(req.headers['proxy-authorization'] || '')
		const expected = `Basic ${Buffer.from(`run:${secret}`).toString('base64')}`
		if (!safeEqual(presented, expected)) {
			socket.end('HTTP/1.1 407 Proxy Authentication Required\r\n\r\n')
			return
		}
		if (egressAuthority === '' || state.token === '') {
			socket.end('HTTP/1.1 503 Service Unavailable\r\n\r\n')
			return
		}
		const [host, port] = splitAuthority(egressAuthority)
		const proxy = net.connect(port, host, () => {
			const auth = Buffer.from(`run:${state.token}`).toString('base64')
			proxy.write(
				`CONNECT ${req.url} HTTP/1.1\r\nHost: ${req.url}\r\nProxy-Authorization: Basic ${auth}\r\n\r\n`,
			)
			if (head && head.length > 0) {
				proxy.write(head)
			}
			proxy.pipe(socket)
			socket.pipe(proxy)
		})
		const pair = { socket, proxy }
		state.tunnels.add(pair)
		const drop = () => {
			state.tunnels.delete(pair)
			socket.destroy()
			proxy.destroy()
		}
		proxy.on('error', drop)
		socket.on('error', drop)
		proxy.on('close', drop)
		socket.on('close', drop)
	}

	return {
		secret,

		/**
		 * Listen on an ephemeral loopback port.
		 *
		 * @returns {Promise<number>} The port.
		 */
		start() {
			state.server = http.createServer(forwardMcp)
			state.server.on('connect', tunnel)
			return new Promise((resolve, reject) => {
				state.server.once('error', reject)
				state.server.listen(0, '127.0.0.1', () => {
					state.port = state.server.address().port
					resolve(state.port)
				})
			})
		},

		/**
		 * Arm the relay with one turn's run token.
		 *
		 * @param {string} token The turn's run token ('' leaves the relay refusing).
		 * @returns {void}
		 */
		beginTurn(token) {
			state.token = typeof token === 'string' ? token : ''
		},

		/**
		 * Disarm the relay and cut every connection the ended turn opened.
		 *
		 * @returns {void}
		 */
		endTurn() {
			state.token = ''
			for (const pair of [...state.tunnels]) {
				pair.socket.destroy()
				pair.proxy.destroy()
			}
			state.tunnels.clear()
			for (const outbound of [...state.requests]) {
				outbound.destroy()
			}
			state.requests.clear()
		},

		/**
		 * Whether a turn's token is currently armed (for tests).
		 *
		 * @returns {boolean} Armed.
		 */
		armed() {
			return state.token !== ''
		},

		/**
		 * Stop listening and drop every connection.
		 *
		 * @returns {void}
		 */
		close() {
			this.endTurn()
			if (state.server !== null) {
				state.server.close()
				if (typeof state.server.closeAllConnections === 'function') {
					state.server.closeAllConnections()
				}
				state.server = null
			}
		},

		/**
		 * The MCP config the pooled process is started with: the same server name,
		 * pointed at the relay, authenticated by the relay secret. Carries no run token.
		 *
		 * @returns {object|null} The config, or null for a text-only process.
		 */
		childMcpConfig() {
			if (upstream === null) {
				return null
			}
			return {
				mcpServers: {
					[upstream.name]: {
						type: 'http',
						url: `http://127.0.0.1:${state.port}/mcp`,
						headers: { Authorization: `Bearer ${secret}` },
					},
				},
			}
		},

		/**
		 * The proxy environment of the pooled process: the relay, never the egress
		 * proxy itself, so no run token is ever in the process's environment.
		 *
		 * @returns {object} Env map ({} when there is no egress proxy).
		 */
		childProxyEnv() {
			if (egressAuthority === '') {
				return {}
			}
			const url = `http://run:${secret}@127.0.0.1:${state.port}`
			return { HTTPS_PROXY: url, https_proxy: url, HTTP_PROXY: url, http_proxy: url }
		},
	}
}

/**
 * Split `host:port` (port defaults to 3128).
 *
 * @param {string} authority The authority.
 * @returns {[string, number]} Host and port.
 */
function splitAuthority(authority) {
	const idx = authority.lastIndexOf(':')
	if (idx === -1) {
		return [authority, 3128]
	}
	return [authority.slice(0, idx), Number(authority.slice(idx + 1)) || 3128]
}

module.exports = { createRelay, bearerOf, firstServer, splitAuthority }

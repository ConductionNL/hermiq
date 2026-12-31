/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * A flow is stored once, by OpenRegister: hermiq lists flows from the engine's
 * endpoint and owns no flow schema, no flow route and no execution route.
 *
 * @spec openspec/specs/flow-authoring/spec.md#requirement-a-flow-is-stored-once-by-openregister-req-fa-002
 */

import axios from '@nextcloud/axios'
import * as fs from 'fs'
import * as path from 'path'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { listFlows } from '../../src/api/flowRuns.js'
import { listAgentFlows } from '../../src/api/flows.js'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (p) => '/index.php' + p }))

const root = path.resolve(__dirname, '../..')
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8')

afterEach(() => {
	vi.clearAllMocks()
})

describe('the flow list', () => {
	it('is requested from the engine, scoped to this app', async () => {
		axios.get.mockResolvedValue({ data: { results: [] } })

		await listAgentFlows('agent-1')

		expect(axios.get).toHaveBeenCalledTimes(1)
		expect(axios.get).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/flows',
			{ params: { app: 'hermiq' } },
		)
	})

	it('reads the engine list for every other flow listing too', async () => {
		axios.get.mockResolvedValue({ data: [{ id: 'f-1' }] })

		expect(await listFlows()).toEqual([{ id: 'f-1' }])
		expect(axios.get.mock.calls[0][0]).toBe(
			'/index.php/apps/openregister/api/flows',
		)
	})

	it('consults no hermiq register or schema', () => {
		const schemas = Object.keys(
			JSON.parse(read('lib/Settings/hermiq_register.json')).components.schemas,
		)

		expect(schemas.filter((name) => /flow/i.test(name))).toEqual([])
	})
})

describe('hermiq owns no flow route or controller', () => {
	it('has no route whose address is a flow address', () => {
		const addresses = [
			...read('appinfo/routes.php').matchAll(/'url'\s*=>\s*'([^']*)'/g),
		].map((match) => match[1])

		expect(addresses.filter((url) => /(^|\/)flows?(\/|$)/.test(url))).toEqual([])
		expect(addresses.length).toBeGreaterThan(0)
	})

	it('has no flow controller', () => {
		const controllers = fs.readdirSync(path.join(root, 'lib/Controller'))

		expect(controllers.filter((file) => /flow/i.test(file))).toEqual([])
		expect(controllers.length).toBeGreaterThan(0)
	})
})

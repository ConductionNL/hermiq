/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * A flow is stored once, by OpenRegister: hermiq lists flows from the engine's
 * endpoint and defines no flow schema, controller or execution route of its own.
 *
 * @spec openspec/specs/flow-authoring/spec.md#requirement-a-flow-is-stored-once-by-openregister-req-fa-002
 */

import axios from '@nextcloud/axios'
import * as fs from 'fs'
import * as path from 'path'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listAgentFlows } from '../../src/api/flows.js'

const root = path.resolve(__dirname, '../..')
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8')

describe('a flow is stored once, by OpenRegister', () => {
	beforeEach(() => {
		vi.restoreAllMocks()
	})

	it('lists flows from the engine endpoint for this app and consults nothing else', async () => {
		const get = vi
			.spyOn(axios, 'get')
			.mockResolvedValue({ data: { results: [] } })

		await listAgentFlows('a1')

		expect(get).toHaveBeenCalledTimes(1)
		expect(get.mock.calls[0][0]).toMatch(/\/apps\/openregister\/api\/flows$/)
		expect(get.mock.calls[0][1]).toEqual({ params: { app: 'hermiq' } })
	})

	it('defines no flow schema in its register', () => {
		const schemas = Object.keys(
			JSON.parse(read('lib/Settings/hermiq_register.json')).components?.schemas
				?? {},
		)

		expect(schemas.filter((key) => /flow/i.test(key))).toEqual([])
	})

	it('has no flow controller and no flow route of its own', () => {
		const controllers = fs.readdirSync(path.join(root, 'lib/Controller'))
		const routeLines = read('appinfo/routes.php')
			.split('\n')
			.filter((line) => /'url'\s*=>\s*'[^']*\/flows?\b/.test(line))

		expect(controllers.filter((file) => /flow/i.test(file))).toEqual([])
		expect(routeLines).toEqual([])
	})
})

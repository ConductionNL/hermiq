// @vitest-environment node
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

/**
 * scripts/webpack/strip-json-notes-loader.js drops the `_note*` keys from the
 * app manifest before it is bundled. Everything else the manifest holds must
 * reach the bundle unchanged.
 */

import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import path from 'node:path'
import { describe, expect, it } from 'vitest'

const require = createRequire(import.meta.url)
const loader = require('../../scripts/webpack/strip-json-notes-loader.js')

const written = readFileSync(
	path.resolve(import.meta.dirname, '../../src/manifest.json'),
	'utf8',
)

/**
 * Every key path in a JSON value, leaves included.
 *
 * @param {unknown} value A parsed JSON value.
 * @param {string} at The path so far.
 * @return {Array<string>} The paths.
 */
function paths(value, at = '') {
	if (value === null || typeof value !== 'object') {
		return [at]
	}
	return Object.entries(value).flatMap(([key, child]) =>
		paths(child, `${at}/${key}`),
	)
}

describe('strip-json-notes-loader', () => {
	it('drops _note keys at every depth and keeps everything else', () => {
		const out = JSON.parse(
			loader(
				JSON.stringify({
					_note: 'top',
					id: 'a',
					pages: [
						{
							_note_route: 'why',
							route: '/x',
							note: 'kept',
							config: { _note: 'deep', n: 0, v: null },
						},
					],
				}),
			),
		)
		expect(out).toEqual({
			id: 'a',
			pages: [{ route: '/x', note: 'kept', config: { n: 0, v: null } }],
		})
	})

	it('bundles the manifest without notes and without losing anything else', () => {
		const stripped = JSON.parse(loader(written))
		const original = JSON.parse(written)
		expect(written).toMatch(/"_note/)
		expect(JSON.stringify(stripped)).not.toMatch(/"_note/)
		expect(paths(stripped)).toEqual(
			paths(original).filter((p) => !/\/_note/.test(p)),
		)
		expect(stripped.pages.length).toBe(original.pages.length)
	})
})

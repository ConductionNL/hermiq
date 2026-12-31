/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The docs home page does not describe the app template's example classes:
 * ExampleToolProvider was replaced by HermiqToolProvider and no longer exists.
 *
 * @spec openspec/specs/beta-alignment/spec.md
 */

import * as fs from 'fs'
import * as path from 'path'
import { describe, expect, it } from 'vitest'

const root = path.resolve(__dirname, '../..')
const home = fs.readFileSync(path.join(root, 'docs/src/pages/index.js'), 'utf8')

describe('the docs home page', () => {
	it('names no template example class', () => {
		expect(home).not.toMatch(/ExampleToolProvider|ExampleWidget/)
	})

	it('only describes a tool provider that ships', () => {
		expect(
			fs.existsSync(path.join(root, 'lib/Mcp/HermiqToolProvider.php')),
		).toBe(true)
		expect(
			fs.existsSync(path.join(root, 'lib/Mcp/ExampleToolProvider.php')),
		).toBe(false)
	})
})

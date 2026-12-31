/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * vector-rag: Hermiq's settings surfaces offer no embedding backend or model
 * selection; embeddings belong to OpenRegister's vector facade. Only a
 * read-only report of the facade's availability may mention embeddings.
 */

import fs from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'

const SRC = path.resolve(__dirname, '../../src')

/**
 * Every .vue and .js file under a directory.
 *
 * @param {string} dir The directory.
 * @return {Array<string>} The file paths.
 */
function sources(dir) {
	return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
		const full = path.join(dir, entry.name)
		if (entry.isDirectory()) {
			return sources(full)
		}
		return /\.(vue|js)$/.test(entry.name) ? [full] : []
	})
}

/**
 * The files whose text configures an embedding backend or model.
 *
 * @param {Array<string>} files The files.
 * @return {Array<string>} The offending files, relative to src/.
 */
export function embeddingConfigurers(files) {
	const pattern =
		/embedding(Provider|Model|Backend)|embedding_(provider|model|backend)/
	return files
		.filter((file) => pattern.test(fs.readFileSync(file, 'utf8')))
		.map((file) => path.relative(SRC, file))
}

describe('vector-rag: Hermiq adds no embedding configuration', () => {
	it('no frontend source offers an embedding provider, model or backend choice', () => {
		const files = sources(SRC)
		expect(files.length).toBeGreaterThan(200)
		expect(embeddingConfigurers(files)).toEqual([])
	})

	it('the admin page still reports the facade without an embedding backend, read-only', () => {
		const admin = fs.readFileSync(path.join(SRC, 'views/AdminRoot.vue'), 'utf8')
		expect(admin).toContain('no-embedding-backend')
	})
})

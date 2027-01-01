/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Flows are called flows, never graphs (flow-authoring).
 *
 * This reads the frontend sources and the English catalogues, so it needs no
 * browser: it asserts that "graph" no longer names a flow in a route, page id,
 * component name, store symbol or translated string. The one place the word is
 * kept on purpose is the legacy `/graphs` address in the manifest, which stays
 * so that links pasted into issues and run logs do not 404.
 */

import { expect, test } from '@playwright/test'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'

const ROOT = join(__dirname, '..', '..', '..')
const SOURCE_DIRS = ['src', 'l10n/source']
const SOURCE_EXT = /\.(vue|js|ts|json)$/
// "graph" as a word or the start of a name (graphs, GraphView), or as a camelCase
// part (flowGraph); graphql, paragraph and the like do not match.
const GRAPH_WORD = /(?<![A-Za-z])[Gg]raph(?!ql|QL)|[a-z]Graph(?!QL)/
// The material-design icon library names its icon GraphOutline; that is its name, not ours.
const ICON_LIBRARY_NAME = /GraphOutline/g

/**
 * Every source file under a directory.
 *
 * @param dir The directory, relative to the repository root.
 * @return The files' absolute paths.
 */
function sourceFiles(dir: string): string[] {
	const abs = join(ROOT, dir)
	try {
		statSync(abs)
	} catch {
		return []
	}

	return readdirSync(abs, { withFileTypes: true }).flatMap((entry) => {
		const path = join(abs, entry.name)
		if (entry.isDirectory()) {
			return sourceFiles(relative(ROOT, path))
		}

		return SOURCE_EXT.test(entry.name) ? [path] : []
	})
}

/**
 * Whether a matching line is one of the deliberately kept legacy addresses.
 *
 * @param file The file's path relative to the repository root.
 * @param line The line that names a graph.
 * @return True for the manifest's old `/graphs` routes and their explanation.
 */
function isLegacyAddress(file: string, line: string): boolean {
	return (
		file === 'src/manifest.json'
		&& (/"route":\s*"\/graphs(\/:id)?"/.test(line)
			|| /"_note":\s*"Legacy path\./.test(line))
	)
}

test.describe('flow-authoring naming', () => {
	// @e2e flow-authoring::no-surface-still-says-graph
	test('no surface still says graph for a flow', () => {
		const offenders: string[] = []
		for (const file of SOURCE_DIRS.flatMap(sourceFiles)) {
			const rel = relative(ROOT, file)
			readFileSync(file, 'utf8')
				.split('\n')
				.forEach((line, index) => {
					const code = line.replace(/^\s*(\/\/|\*|\/\*)\s?.*$/, '')
					if (
						GRAPH_WORD.test(code.replace(ICON_LIBRARY_NAME, ''))
						&& !isLegacyAddress(rel, code)
					) {
						offenders.push(
							`${rel}:${index + 1}: ${line.trim().slice(0, 100)}`,
						)
					}
				})
		}

		expect(offenders, 'a flow is not called a graph').toEqual([])
	})

	test('the legacy graph addresses are still declared, so old links do not 404', () => {
		const manifest = readFileSync(join(ROOT, 'src/manifest.json'), 'utf8')
		expect(manifest).toMatch(/"route":\s*"\/graphs"/)
		expect(manifest).toMatch(/"route":\s*"\/graphs\/:id"/)
	})
})

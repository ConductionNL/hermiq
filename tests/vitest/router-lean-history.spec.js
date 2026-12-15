// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

/**
 * The app router builds its history with nextcloud-vue's createLeanWebHistory,
 * so leaving a page does not force a restyle and layout (vue-router's unload
 * scroll save reads window.scrollX/Y while the style is dirty).
 */
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const mainSource = readFileSync(resolve(__dirname, '../../src/main.js'), 'utf8')

describe('router history', () => {
	it("is created through createLeanWebHistory with vue-router's createWebHistory", () => {
		expect(mainSource).toMatch(
			/history:\s*createLeanWebHistory\(createWebHistory,\s*routerBase\(\)\)/,
		)
	})

	it('never calls createWebHistory directly', () => {
		expect(mainSource).not.toMatch(/createWebHistory\(/)
	})

	it('uses a createLeanWebHistory the installed library exports', () => {
		const libraryIndex = readFileSync(
			resolve(
				__dirname,
				'../../node_modules/@conduction/nextcloud-vue/src/index.js',
			),
			'utf8',
		)
		expect(libraryIndex).toMatch(/export \{ createLeanWebHistory \}/)
	})
})

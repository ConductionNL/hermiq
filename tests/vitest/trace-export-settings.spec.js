/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * TraceExportSettings: the form it starts from, what a load and a save do with
 * the server's answer and how a failure is shown.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../src/api/traceExport.js', () => ({
	getTraceExport: vi.fn(),
	setTraceExport: vi.fn(),
}))

const api = await import('../../src/api/traceExport.js')
const { default: TraceExportSettings } =
	await import('../../src/components/settings/TraceExportSettings.vue')

/**
 * The component's data, mixin state and bound methods in one context.
 *
 * @return {object} The context.
 */
function block() {
	const mixin = TraceExportSettings.mixins[0]
	const ctx = {
		...mixin.data(),
		...TraceExportSettings.data(),
		t: (app, text) => text,
	}
	for (const [name, fn] of Object.entries({
		...mixin.methods,
		...TraceExportSettings.methods,
	})) {
		ctx[name] = fn.bind(ctx)
	}
	return ctx
}

beforeEach(() => {
	api.getTraceExport.mockReset()
	api.setTraceExport.mockReset()
})

describe('TraceExportSettings', () => {
	it('starts disabled, with bearer auth, runs and chat as sources and metadata only', () => {
		const { form, destinationNotice } = block()
		expect(form).toMatchObject({
			enabled: false,
			endpoint: '',
			authScheme: 'bearer',
			sources: ['runs', 'chat'],
			content: 'metadata',
			allowPrivateEndpoint: false,
		})
		expect(destinationNotice).toBe('')
	})

	it('offers the basic, bearer and API key schemes', () => {
		const ctx = block()
		const schemes = TraceExportSettings.computed.authSchemes.call(ctx)
		expect(schemes.map((scheme) => scheme.id)).toEqual([
			'basic',
			'bearer',
			'apikey',
		])
	})

	it('applies the server settings over the form and keeps what it did not send', () => {
		const ctx = block()
		ctx.apply({
			settings: { enabled: true, endpoint: 'https://otel' },
			destinationNotice: 'sent to otel',
		})
		expect(ctx.form).toMatchObject({
			enabled: true,
			endpoint: 'https://otel',
			authScheme: 'bearer',
		})
		expect(ctx.destinationNotice).toBe('sent to otel')
	})

	it('loads the settings behind the loading flag', async () => {
		const ctx = block()
		let during
		api.getTraceExport.mockImplementation(async () => {
			during = ctx.loading
			return { settings: { endpoint: 'e' }, destinationNotice: 'n' }
		})
		await ctx.load()
		expect(during).toBe(true)
		expect(ctx.loading).toBe(false)
		expect(ctx.form.endpoint).toBe('e')
	})

	it('saves the form behind the busy flag and shows the answer', async () => {
		const ctx = block()
		ctx.form.endpoint = 'https://new'
		api.setTraceExport.mockImplementation(async (sent) => ({
			settings: { endpoint: sent.endpoint + '/v1' },
			destinationNotice: 'saved',
		}))
		await ctx.save()
		expect(api.setTraceExport).toHaveBeenCalledWith(
			expect.objectContaining({
				endpoint: 'https://new',
				authScheme: 'bearer',
			}),
		)
		expect(ctx.form.endpoint).toBe('https://new/v1')
		expect(ctx.destinationNotice).toBe('saved')
		expect(ctx.busy).toBe(false)
	})

	it("shows the server's wording when a save fails and keeps the form", async () => {
		const ctx = block()
		ctx.form.endpoint = 'http://private'
		api.setTraceExport.mockImplementation(async () => {
			throw Object.assign(new Error('400'), {
				response: { data: { error: 'Private endpoint refused' } },
			})
		})
		await ctx.save()
		expect(ctx.error).toBe('Private endpoint refused')
		expect(ctx.form.endpoint).toBe('http://private')
		expect(ctx.busy).toBe(false)
	})
})

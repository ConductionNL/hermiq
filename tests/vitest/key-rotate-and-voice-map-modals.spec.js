/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * KeyRotateModal: closing wipes the typed secret, a save sends it trimmed and
 * reports the rotation, a failure shows its message. SpeechVoiceMapModal:
 * the rows made when it opens and the language-to-voice map they produce.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../src/components/settings/keyVault.js', () => ({
	rotateSecret: vi.fn(),
}))

const { rotateSecret } = await import('../../src/components/settings/keyVault.js')
const { default: KeyRotateModal } =
	await import('../../src/modals/KeyRotateModal.vue')
const { default: SpeechVoiceMapModal } =
	await import('../../src/modals/SpeechVoiceMapModal.vue')

/**
 * A modal's data, props and bound methods in one context that records emits.
 *
 * @param {object} component The component.
 * @param {object} props The prop values.
 * @return {object} The context.
 */
function context(component, props = {}) {
	const ctx = {
		...component.data(),
		...props,
		$emit: vi.fn(),
		t: (app, text) => text,
	}
	for (const [name, fn] of Object.entries(component.methods)) {
		ctx[name] = fn.bind(ctx)
	}
	return ctx
}

beforeEach(() => {
	rotateSecret.mockReset()
})

describe('KeyRotateModal', () => {
	it('wipes the secret and the error when it closes', () => {
		const ctx = context(KeyRotateModal)
		ctx.secret = 'sk-123'
		ctx.error = 'old'
		ctx.close()
		expect(ctx.secret).toBe('')
		expect(ctx.error).toBe('')
		expect(ctx.$emit).toHaveBeenCalledWith('close')
	})

	it('rotates with the trimmed secret, wipes it and reports the key', async () => {
		const ctx = context(KeyRotateModal, { keyId: 'k1' })
		ctx.secret = '  sk-new  '
		let during
		rotateSecret.mockImplementation(async () => {
			during = ctx.busy
		})
		await ctx.save()
		expect(rotateSecret).toHaveBeenCalledWith('k1', 'sk-new')
		expect(during).toBe(true)
		expect(ctx.secret).toBe('')
		expect(ctx.busy).toBe(false)
		expect(ctx.$emit.mock.calls).toEqual([['rotated', 'k1'], ['close']])
	})

	it("shows the server's message when the rotation fails and keeps the dialog open", async () => {
		const ctx = context(KeyRotateModal, { keyId: 'k1' })
		ctx.secret = 'sk-new'
		rotateSecret.mockImplementation(async () => {
			throw Object.assign(new Error('403'), {
				response: { data: { message: 'Not yours' } },
			})
		})
		await ctx.save()
		expect(ctx.error).toBe('Not yours')
		expect(ctx.secret).toBe('sk-new')
		expect(ctx.busy).toBe(false)
		expect(ctx.$emit).not.toHaveBeenCalled()
	})

	it('falls back to a generic message without a server one', async () => {
		const ctx = context(KeyRotateModal, { keyId: 'k1' })
		rotateSecret.mockImplementation(async () => {
			throw new Error('network')
		})
		await ctx.save()
		expect(ctx.error).toBe('The key could not be rotated.')
	})
})

describe('SpeechVoiceMapModal', () => {
	it('makes a row per stored voice when it opens', () => {
		const ctx = context(SpeechVoiceMapModal, {
			voices: { nl: 'Fenna', en: 'Ava' },
		})
		SpeechVoiceMapModal.watch.show.call(ctx, true)
		expect(ctx.rows).toEqual([
			{ language: 'nl', voice: 'Fenna' },
			{ language: 'en', voice: 'Ava' },
		])
	})

	it('starts with one empty row when nothing is stored', () => {
		const ctx = context(SpeechVoiceMapModal, { voices: {} })
		SpeechVoiceMapModal.watch.show.call(ctx, true)
		expect(ctx.rows).toEqual([{ language: '', voice: '' }])
		const without = context(SpeechVoiceMapModal, { voices: null })
		SpeechVoiceMapModal.watch.show.call(without, true)
		expect(without.rows).toEqual([{ language: '', voice: '' }])
	})

	it('leaves the rows alone when it closes', () => {
		const ctx = context(SpeechVoiceMapModal, { voices: { nl: 'Fenna' } })
		ctx.rows = [{ language: 'x', voice: 'y' }]
		SpeechVoiceMapModal.watch.show.call(ctx, false)
		expect(ctx.rows).toEqual([{ language: 'x', voice: 'y' }])
	})

	it('maps only complete, trimmed rows, the last row of a language winning', () => {
		const ctx = context(SpeechVoiceMapModal)
		ctx.rows = [
			{ language: ' nl ', voice: ' Fenna ' },
			{ language: 'en', voice: '' },
			{ language: '', voice: 'Ava' },
			{ language: null, voice: null },
			{ language: 'de', voice: 'Vicki' },
			{ language: 'nl', voice: 'Colette' },
		]
		expect(ctx.asMap()).toEqual({ nl: 'Colette', de: 'Vicki' })
	})
})

/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * TranslateRecordingModal, the parts the first spec leaves: the line for each
 * residency, choosing an audio file from Files, and recording with the
 * microphone until it is stopped.
 *
 * @spec openspec/specs/speech-services/spec.md#requirement-a-person-can-translate-a-recording-and-hear-the-result-req-strn-001
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.stubGlobal('t', (app, text, vars = {}) =>
	text.replace(/{(\w+)}/g, (match, key) =>
		key in vars ? String(vars[key]) : match,
	),
)

const picked = { callback: null, mimeTypes: null, pick: vi.fn() }
vi.mock('@nextcloud/dialogs', () => ({
	getFilePickerBuilder: () => {
		const builder = {
			setMultiSelect: () => builder,
			allowDirectories: () => builder,
			setMimeTypeFilter: (types) => {
				picked.mimeTypes = types
				return builder
			},
			addButton: (button) => {
				picked.callback = button.callback
				return builder
			},
			build: () => ({ pick: () => picked.pick() }),
		}
		return builder
	},
}))

vi.mock('../../src/api/speech.js', () => ({
	translateRecording: vi.fn(),
	translationWhere: vi.fn(),
}))

const { default: Modal } =
	await import('../../src/modals/TranslateRecordingModal.vue')

/**
 * The modal's data, computed values and bound methods in one context.
 *
 * @param {object} state What the test sets on top of the initial data.
 * @return {object} The context.
 */
function context(state = {}) {
	const ctx = { ...Modal.data(), $emit: vi.fn(), ...state }
	for (const [name, fn] of Object.entries(Modal.methods)) {
		ctx[name] = fn.bind(ctx)
	}
	for (const [name, fn] of Object.entries(Modal.computed)) {
		Object.defineProperty(ctx, name, { get: fn.bind(ctx), configurable: true })
	}
	return ctx
}

const enabled = {
	enabled: true,
	provider: 'acme',
	model: 'm1',
	residency: '',
	refusal: '',
	voices: [],
}

beforeEach(() => {
	picked.callback = null
	picked.mimeTypes = null
	picked.pick = vi.fn().mockResolvedValue(undefined)
})

describe('TranslateRecordingModal where the translation runs', () => {
	it('says it runs on this server for an on-premise provider', () => {
		expect(
			context({ where: { ...enabled, residency: 'on-premise' } }).whereLine,
		).toBe('Translation runs on m1 on this server.')
	})

	it('names the provider and says in the EU', () => {
		expect(context({ where: { ...enabled, residency: 'eu' } }).whereLine).toBe(
			'Translation runs on m1 (acme), in the EU.',
		)
	})

	it('names the provider and says outside the EU', () => {
		expect(
			context({ where: { ...enabled, residency: 'outside-eu' } }).whereLine,
		).toBe('Translation runs on m1 (acme), outside the EU.')
	})

	it('says where it runs has not been declared when the residency is unknown', () => {
		expect(context({ where: enabled }).whereLine).toBe(
			'Translation runs on m1 (acme); where it runs has not been declared.',
		)
	})
})

describe('TranslateRecordingModal choosing a file', () => {
	it('offers audio files only and keeps the file chosen by id, dropping a recording', async () => {
		const ctx = context({ blob: new Blob(['x']) })

		await ctx.chooseFile()
		picked.callback([{ fileid: 42, basename: 'voicemail.mp3' }])

		expect(picked.mimeTypes).toContain('audio/mpeg')
		expect(picked.mimeTypes.every((type) => type.startsWith('audio/'))).toBe(
			true,
		)
		expect(ctx.file).toEqual({ fileId: 42, name: 'voicemail.mp3' })
		expect(ctx.blob).toBeNull()
		expect(ctx.recordingLabel).toBe('voicemail.mp3')
	})

	it('keeps the earlier choice when nothing is picked', async () => {
		const ctx = context({ file: { fileId: 1, name: 'a.mp3' } })

		await ctx.chooseFile()
		picked.callback([])

		expect(ctx.file).toEqual({ fileId: 1, name: 'a.mp3' })
	})

	it('is not an error when the picker is closed without a choice', async () => {
		picked.pick = vi.fn().mockRejectedValue(new Error('closed'))
		const ctx = context()

		await expect(ctx.chooseFile()).resolves.toBeUndefined()
		expect(ctx.error).toBe('')
	})
})

describe('TranslateRecordingModal recording', () => {
	/**
	 * A stand-in microphone and recorder that can be driven by the test.
	 *
	 * @return {{recorders: object[], track: {stop: Function}}} What the test drives.
	 */
	function fakeMicrophone() {
		const track = { stop: vi.fn() }
		const recorders = []
		vi.stubGlobal('navigator', {
			mediaDevices: {
				getUserMedia: vi
					.fn()
					.mockResolvedValue({ getTracks: () => [track] }),
			},
		})
		vi.stubGlobal(
			'MediaRecorder',
			class {
				constructor() {
					this.mimeType = 'audio/ogg'
					recorders.push(this)
				}

				start() {}

				stop() {
					this.onstop()
				}
			},
		)
		return { recorders, track }
	}

	it('records until stopped, then keeps the recording instead of a file', async () => {
		const { recorders, track } = fakeMicrophone()
		const ctx = context({ file: { fileId: 3, name: 'old.mp3' } })

		await ctx.toggleRecording()
		expect(ctx.recording).toBe(true)
		expect(ctx.recordingLabel).toBe('Recording…')

		recorders[0].ondataavailable({ data: new Blob(['abc']) })
		recorders[0].ondataavailable({ data: new Blob([]) })
		await ctx.toggleRecording()

		expect(ctx.recording).toBe(false)
		expect(ctx.recorder).toBeNull()
		expect(ctx.file).toBeNull()
		expect(ctx.blob.type).toBe('audio/ogg')
		expect(ctx.blob.size).toBe(3)
		expect(track.stop).toHaveBeenCalled()
		expect(ctx.recordingLabel).toBe('Your recording')
	})

	it('stops a running recording when the dialog closes', async () => {
		const { recorders } = fakeMicrophone()
		const ctx = context()
		await ctx.toggleRecording()

		ctx.stopRecorder()
		// The recorder stops through a promise, so the state settles a tick later.
		await Promise.resolve()
		await Promise.resolve()

		expect(ctx.recording).toBe(false)
		expect(recorders[0]).toBeDefined()
	})
})

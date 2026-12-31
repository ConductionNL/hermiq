/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * TranslateRecordingModal: the line saying where a translation runs, when the
 * dialog can start, what the recording button shows, what opening resets and
 * what a start sends, reports or shows as a failure.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.stubGlobal('t', (app, text, vars = {}) =>
	text.replace(/{(\w+)}/g, (match, key) =>
		key in vars ? String(vars[key]) : match,
	),
)

vi.mock('../../src/api/speech.js', () => ({
	translateRecording: vi.fn(),
	translationWhere: vi.fn(),
}))

const speech = await import('../../src/api/speech.js')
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
	speech.translateRecording.mockReset()
	speech.translationWhere.mockReset()
})

describe('TranslateRecordingModal whereLine', () => {
	it('says translation is not enabled when the organisation has not enabled it', () => {
		expect(context().whereLine).toBe(
			'Translating a recording has not been enabled by your organisation yet.',
		)
	})

	it('shows a refusal as it is', () => {
		expect(
			context({ where: { ...enabled, refusal: 'Not allowed' } }).whereLine,
		).toBe('Not allowed')
	})

	it('is empty without a provider', () => {
		expect(context({ where: { ...enabled, provider: '' } }).whereLine).toBe('')
	})

	it.each([
		['on-premise', 'Translation runs on m1 on this server.'],
		['eu', 'Translation runs on m1 (acme), in the EU.'],
		['outside-eu', 'Translation runs on m1 (acme), outside the EU.'],
		['', 'Translation runs on m1 (acme); where it runs has not been declared.'],
	])('describes residency %s', (residency, line) => {
		expect(context({ where: { ...enabled, residency } }).whereLine).toBe(line)
	})

	it('names the provider when the model is not known', () => {
		expect(
			context({ where: { ...enabled, model: '', residency: 'on-premise' } })
				.whereLine,
		).toBe('Translation runs on acme on this server.')
	})
})

describe('TranslateRecordingModal state', () => {
	const ready = {
		where: enabled,
		file: { fileId: 5, name: 'a.mp3' },
		target: { id: 'nl' },
		session: { uuid: 's1' },
	}

	it('can start with a recording, a target, an enabled provider and a session', () => {
		expect(context(ready).canStart).toBe(true)
		expect(
			context({ ...ready, file: null, blob: new Blob(['x']) }).canStart,
		).toBe(true)
	})

	it.each([
		['busy', { busy: true }],
		['recording', { recording: true }],
		['no recording', { file: null, blob: null }],
		['no target', { target: null }],
		['not enabled', { where: { ...enabled, enabled: false } }],
		['refused', { where: { ...enabled, refusal: 'no' } }],
		['no session', { session: null }],
		['session without uuid', { session: {} }],
	])('cannot start when %s', (name, change) => {
		expect(context({ ...ready, ...change }).canStart).toBe(false)
	})

	it('labels the recording button by state', () => {
		expect(context().recordingLabel).toBe('')
		expect(context({ blob: new Blob(['x']) }).recordingLabel).toBe(
			'Your recording',
		)
		expect(context({ file: { name: 'a.mp3' } }).recordingLabel).toBe('a.mp3')
		expect(
			context({ file: { name: 'a.mp3' }, recording: true }).recordingLabel,
		).toBe('Recording…')
	})

	it('offers detect-the-language first among the sorted source languages', () => {
		const options = context().sourceOptions
		expect(options[0]).toEqual({ id: '', label: 'Detect the language' })
		expect(options.length).toBeGreaterThan(1)
		const labels = options.slice(1).map((o) => o.label)
		expect(labels).toEqual([...labels].sort((a, b) => a.localeCompare(b, 'en')))
	})
})

describe('TranslateRecordingModal opening and closing', () => {
	it('resets the dialog and reads where translation runs when it opens', async () => {
		speech.translationWhere.mockResolvedValue(enabled)
		const ctx = context({
			file: { name: 'old' },
			blob: 1,
			error: 'old',
			target: { id: 'x' },
		})
		await Modal.watch.show.call(ctx, true)
		expect(ctx.file).toBeNull()
		expect(ctx.blob).toBeNull()
		expect(ctx.error).toBe('')
		expect(ctx.target).toBeNull()
		expect(ctx.source.id).toBe('')
		expect(ctx.where).toEqual(enabled)
	})

	it('treats a failed read as not enabled', async () => {
		speech.translationWhere.mockImplementation(async () => {
			throw new Error('down')
		})
		const ctx = context({ where: enabled })
		await Modal.watch.show.call(ctx, true)
		expect(ctx.where.enabled).toBe(false)
		expect(ctx.where.voices).toEqual([])
	})

	it('stops a running recorder when it closes, or is unmounted', async () => {
		const recorder = { stop: vi.fn() }
		const ctx = context({ recorder, recording: true })
		await Modal.watch.show.call(ctx, false)
		expect(recorder.stop).toHaveBeenCalledTimes(1)
		Modal.beforeUnmount.call(ctx)
		expect(recorder.stop).toHaveBeenCalledTimes(2)
	})

	it('does not touch a recorder that is not recording', () => {
		const recorder = { stop: vi.fn() }
		context({ recorder, recording: false }).stopRecorder()
		expect(recorder.stop).not.toHaveBeenCalled()
		expect(() => context().stopRecorder()).not.toThrow()
	})

	it('stops the recording when the button is pressed while recording', async () => {
		const recorder = { stop: vi.fn() }
		await context({ recorder, recording: true }).toggleRecording()
		expect(recorder.stop).toHaveBeenCalledTimes(1)
	})

	it('shows a message when the microphone is refused', async () => {
		const original = globalThis.navigator
		vi.stubGlobal('navigator', {
			mediaDevices: {
				getUserMedia: async () => {
					throw new Error('denied')
				},
			},
		})
		const ctx = context()
		await ctx.toggleRecording()
		expect(ctx.error).toBe('Microphone access was refused.')
		expect(ctx.recording).toBe(false)
		vi.stubGlobal('navigator', original)
	})
})

describe('TranslateRecordingModal start', () => {
	const ready = {
		where: enabled,
		target: { id: 'nl' },
		source: { id: 'en' },
		session: { uuid: 's1' },
	}

	it('does nothing when it cannot start', async () => {
		await context({ ...ready, file: null, blob: null }).start()
		expect(speech.translateRecording).not.toHaveBeenCalled()
	})

	it('sends a chosen file by id and reports the result', async () => {
		speech.translateRecording.mockResolvedValue({ text: 'hallo' })
		const ctx = context({ ...ready, file: { fileId: 5, name: 'a.mp3' } })
		await ctx.start()
		expect(speech.translateRecording).toHaveBeenCalledWith({
			targetLanguage: 'nl',
			sourceLanguage: 'en',
			fileId: 5,
			blob: null,
			sessionId: 's1',
		})
		expect(ctx.$emit).toHaveBeenCalledWith('translated', { text: 'hallo' })
		expect(ctx.busy).toBe(false)
	})

	it('sends a made recording as a blob, with detected source language', async () => {
		speech.translateRecording.mockResolvedValue({})
		const blob = new Blob(['x'])
		await context({ ...ready, source: { id: '' }, blob }).start()
		expect(speech.translateRecording).toHaveBeenCalledWith(
			expect.objectContaining({ sourceLanguage: '', fileId: 0, blob }),
		)
	})

	it("shows the server's error, or a generic one, and drops the busy flag", async () => {
		const ctx = context({ ...ready, file: { fileId: 5, name: 'a.mp3' } })
		speech.translateRecording.mockImplementation(async () => {
			throw Object.assign(new Error('x'), {
				response: { data: { error: 'Too long' } },
			})
		})
		await ctx.start()
		expect(ctx.error).toBe('Too long')
		speech.translateRecording.mockImplementation(async () => {
			throw new Error('x')
		})
		await ctx.start()
		expect(ctx.error).toBe('The recording could not be translated.')
		expect(ctx.busy).toBe(false)
		expect(ctx.$emit).not.toHaveBeenCalled()
	})
})

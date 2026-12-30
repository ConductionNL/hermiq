/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The speech API helper (chat-speech-and-translate): the routes it calls, what
 * it sends, and how it reads the answers back. Every helper takes the HTTP
 * client as its last argument, so the tests pass their own.
 *
 * @spec openspec/changes/archive/2026-12-06-chat-translate-a-recording/tasks.md#task-4-the-voice-map-in-admin-settings
 */

import { describe, expect, it, vi } from 'vitest'
import {
	getSpeechVoices,
	saveSpeechVoices,
	speechCapabilities,
	synthesise,
	transcribe,
	translateRecording,
	translationWhere,
} from '../../src/api/speech.js'

/**
 * An HTTP client that answers every call with one body.
 *
 * @param {object} data The response body.
 * @return {{get: Function, post: Function, put: Function}} The client.
 */
function http(data) {
	return {
		get: vi.fn().mockResolvedValue({ data }),
		post: vi.fn().mockResolvedValue({ data }),
		put: vi.fn().mockResolvedValue({ data }),
	}
}

describe('speech capabilities', () => {
	it('is available only when the server says so', async () => {
		expect(await speechCapabilities(http({ available: true }))).toEqual({
			available: true,
		})
		expect(await speechCapabilities(http({ available: 'yes' }))).toEqual({
			available: false,
		})
		expect(await speechCapabilities(http(null))).toEqual({ available: false })
	})

	it('is not available when the call fails', async () => {
		const client = { get: vi.fn().mockRejectedValue(new Error('offline')) }

		expect(await speechCapabilities(client)).toEqual({ available: false })
		expect(client.get).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/speech/capabilities',
		)
	})
})

describe('transcribe and synthesise', () => {
	it('posts the audio as a form, with the language when there is one, and returns the text', async () => {
		const client = http({ text: 'hallo' })

		expect(await transcribe(new Blob(['x']), 'nl', client)).toBe('hallo')

		const [url, form] = client.post.mock.calls[0]
		expect(url).toBe('/index.php/apps/hermiq/api/speech/transcriptions')
		expect(form.get('audio').name).toBe('dictation.webm')
		expect(form.get('language')).toBe('nl')
	})

	it('leaves the language out when none is given, and reads an unexpected answer as no text', async () => {
		const client = http({ text: 42 })

		expect(await transcribe(new Blob(['x']), '', client)).toBe('')
		expect(client.post.mock.calls[0][1].has('language')).toBe(false)
	})

	it('asks for the speech of a text as a blob', async () => {
		const audio = new Blob(['a'])
		const client = http(audio)

		expect(await synthesise('Hello', client)).toBe(audio)
		expect(client.post).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/speech/speech',
			{ text: 'Hello' },
			{ responseType: 'blob' },
		)
	})
})

describe('translation', () => {
	it('reads where a translation runs, with every field as text and the voices as a list', async () => {
		const client = http({
			enabled: true,
			provider: 'acme',
			model: 7,
			voices: ['nl', 2],
		})

		expect(await translationWhere(client)).toEqual({
			enabled: true,
			provider: 'acme',
			model: '7',
			residency: '',
			location: '',
			refusal: '',
			voices: ['nl', '2'],
		})
		expect(client.get).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/speech/translations/where',
		)
	})

	it('reads an empty answer as disabled with no voices', async () => {
		expect(await translationWhere(http(null))).toEqual({
			enabled: false,
			provider: '',
			model: '',
			residency: '',
			location: '',
			refusal: '',
			voices: [],
		})
	})

	it('sends a chosen file by id, with the languages and the session', async () => {
		const client = http({ ok: true })

		const result = await translateRecording(
			{
				targetLanguage: 'nl',
				sourceLanguage: 'en',
				fileId: 42,
				blob: new Blob(['x']),
				sessionId: 's1',
			},
			client,
		)

		const [url, form] = client.post.mock.calls[0]
		expect(result).toEqual({ ok: true })
		expect(url).toBe('/index.php/apps/hermiq/api/speech/translations')
		expect(form.get('targetLanguage')).toBe('nl')
		expect(form.get('sourceLanguage')).toBe('en')
		expect(form.get('sessionId')).toBe('s1')
		expect(form.get('fileId')).toBe('42')
		expect(form.has('audio')).toBe(false)
	})

	it('sends a made recording as audio when there is no file, and leaves out what is not given', async () => {
		const client = http({})

		await translateRecording(
			{ targetLanguage: 'fr', blob: new Blob(['x']) },
			client,
		)

		const form = client.post.mock.calls[0][1]
		expect(form.get('audio').name).toBe('recording.webm')
		expect(form.has('fileId')).toBe(false)
		expect(form.has('sourceLanguage')).toBe(false)
		expect(form.has('sessionId')).toBe(false)
	})
})

describe('speech voices', () => {
	it('reads the stored map as a copy, and an empty one when there is none', async () => {
		const stored = { nl: 'Fenna' }
		const read = await getSpeechVoices(http({ voices: stored }))

		expect(read).toEqual(stored)
		expect(read).not.toBe(stored)
		expect(await getSpeechVoices(http({}))).toEqual({})
	})

	it('saves the map and reads back what the server stored', async () => {
		const client = http({ voices: { nl: 'Fenna' } })

		expect(await saveSpeechVoices({ nl: 'Fenna', xx: '' }, client)).toEqual({
			nl: 'Fenna',
		})
		expect(client.put).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/settings/speech-voices',
			{
				voices: { nl: 'Fenna', xx: '' },
			},
		)
	})
})

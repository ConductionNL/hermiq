/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchAgentList } from '../../src/utils/agentList.js'
import { startRecording } from '../../src/utils/speech.js'

const store = {
	registerObjectType: vi.fn(),
	fetchCollection: vi.fn(),
}

vi.mock('../../src/store/store.js', () => ({
	useAgentStore: () => store,
}))

describe('fetchAgentList', () => {
	it('registers the agent type and returns the collection', async () => {
		store.fetchCollection.mockResolvedValueOnce([{ id: 'a' }])
		await expect(fetchAgentList()).resolves.toEqual([{ id: 'a' }])
		expect(store.registerObjectType).toHaveBeenCalledWith(
			'agent',
			'agent',
			'hermiq',
		)
		expect(store.fetchCollection).toHaveBeenCalledWith('agent')
	})

	it('returns an empty list for a non-list answer or a failed read', async () => {
		store.fetchCollection.mockResolvedValueOnce(null)
		await expect(fetchAgentList()).resolves.toEqual([])
		store.fetchCollection.mockRejectedValueOnce(new Error('down'))
		await expect(fetchAgentList()).resolves.toEqual([])
	})
})

describe('startRecording', () => {
	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('keeps the non-empty chunks, stops the microphone and resolves one blob', async () => {
		const track = { stop: vi.fn() }
		const stream = { getTracks: () => [track] }
		let recorder
		vi.stubGlobal('navigator', {
			mediaDevices: { getUserMedia: vi.fn().mockResolvedValue(stream) },
		})
		vi.stubGlobal(
			'MediaRecorder',
			class {
				constructor(s) {
					expect(s).toBe(stream)
					this.mimeType = 'audio/ogg'
					this.start = vi.fn()
					recorder = this
				}

				stop() {
					this.ondataavailable({ data: new Blob(['ab']) })
					this.ondataavailable({ data: new Blob([]) })
					this.onstop()
				}
			},
		)

		const recording = await startRecording()
		expect(recorder.start).toHaveBeenCalled()
		const blob = await recording.stop()
		expect(blob.type).toBe('audio/ogg')
		expect(blob.size).toBe(2)
		expect(track.stop).toHaveBeenCalled()
	})
})

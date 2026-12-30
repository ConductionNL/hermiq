/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * memory-knowledge-bases: what the sources widget does when the owner acts:
 * a failed load, uploading documents, adding files or a folder from Files,
 * removing a source, a failed save, and how a source is named and described.
 *
 * @spec openspec/specs/knowledge-bases/spec.md#requirement-an-owner-can-create-a-knowledge-base-and-fill-it-from-files-req-kb-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({
	fetchSources: vi.fn(),
	uploadDocuments: vi.fn(),
	fetchObject: vi.fn(),
	saveObject: vi.fn(),
	showSuccess: vi.fn(),
	picker: { callback: null, folders: null, pick: vi.fn() },
}))

vi.mock('../../src/api/knowledgeBases.js', () => ({
	fetchSources: (...args) => api.fetchSources(...args),
	uploadDocuments: (...args) => api.uploadDocuments(...args),
}))
vi.mock('../../src/store/store.js', () => ({
	useKnowledgeBaseStore: () => ({
		registerObjectType: vi.fn(),
		fetchObject: (...args) => api.fetchObject(...args),
		saveObject: (...args) => api.saveObject(...args),
	}),
}))
vi.mock('@nextcloud/dialogs', () => ({
	showSuccess: (...args) => api.showSuccess(...args),
	getFilePickerBuilder: () => {
		const builder = {
			setMultiSelect: () => builder,
			allowDirectories: (folders) => {
				api.picker.folders = folders
				return builder
			},
			setMimeTypeFilter: () => builder,
			addButton: (button) => {
				api.picker.callback = button.callback
				return builder
			},
			build: () => ({ pick: () => api.picker.pick() }),
		}
		return builder
	},
}))

const { default: KnowledgeBaseSources } =
	await import('../../src/widgets/KnowledgeBaseSources.vue')

const KB = { id: 'kb-1', name: 'Inkoopbeleid', sources: [] }
const FILE = { type: 'file', fileId: 7, path: 'Docs/a.pdf', indexState: 'indexed' }

/**
 * Mount the widget and wait for its first load.
 *
 * @return {Promise<object>} The wrapper.
 */
async function widget() {
	const wrapper = mount(KnowledgeBaseSources, {
		global: {
			mocks: {
				$route: { params: { id: 'kb-1' } },
				t: (app, text, vars) =>
					text.replace(/\{(\w+)\}/g, (m, k) => vars?.[k] ?? m),
				n: (app, singular, plural, count, vars) =>
					(count === 1 ? singular : plural).replace(
						/\{(\w+)\}/g,
						(m, k) => vars?.[k] ?? m,
					),
			},
			stubs: {
				NcButton: { template: '<button><slot /></button>' },
				NcLoadingIcon: true,
				NcNoteCard: { template: '<div class="note"><slot /></div>' },
			},
		},
	})
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	for (const fn of [
		api.fetchSources,
		api.uploadDocuments,
		api.fetchObject,
		api.saveObject,
		api.showSuccess,
		api.picker.pick,
	]) {
		fn.mockReset()
	}
	api.fetchObject.mockResolvedValue(KB)
	api.fetchSources.mockResolvedValue({ sources: [FILE], searchAvailable: true })
	api.saveObject.mockResolvedValue({})
	api.picker.pick.mockResolvedValue(undefined)
})

describe('KnowledgeBaseSources actions', () => {
	it('shows an error card when the knowledge base cannot be loaded', async () => {
		api.fetchSources.mockRejectedValue(new Error('offline'))

		const wrapper = await widget()

		expect(wrapper.vm.error).toBe('offline')
		expect(wrapper.vm.loading).toBe(false)
	})

	it('uploads the chosen documents, says how many, empties the input and reloads', async () => {
		const wrapper = await widget()
		const input = {
			files: [new File(['a'], 'a.txt'), new File(['b'], 'b.txt')],
			value: 'a.txt',
		}

		await wrapper.vm.onUpload({ target: input })

		expect(api.uploadDocuments).toHaveBeenCalledWith('kb-1', input.files)
		expect(api.showSuccess).toHaveBeenCalledWith('2 documents uploaded')
		expect(input.value).toBe('')
		expect(api.fetchSources).toHaveBeenCalledTimes(2)
	})

	it('says one document when one is uploaded, and does nothing without files', async () => {
		const wrapper = await widget()

		await wrapper.vm.onUpload({
			target: { files: [new File(['a'], 'a.txt')], value: '' },
		})
		expect(api.showSuccess).toHaveBeenCalledWith('1 document uploaded')

		api.uploadDocuments.mockClear()
		await wrapper.vm.onUpload({ target: { files: [] } })
		await wrapper.vm.onUpload(undefined)
		expect(api.uploadDocuments).not.toHaveBeenCalled()
	})

	it('frees the widget and still reloads when an upload fails', async () => {
		api.uploadDocuments.mockRejectedValue({
			response: { data: { error: 'File too large.' } },
		})
		const wrapper = await widget()

		await wrapper.vm.onUpload({
			target: { files: [new File(['a'], 'a.txt')], value: '' },
		})

		expect(wrapper.vm.busy).toBe(false)
		expect(api.showSuccess).not.toHaveBeenCalled()
		expect(api.fetchSources).toHaveBeenCalledTimes(2)
	})

	it('adds the picked files as sources, keeping the stored ones and leaving out a known file', async () => {
		const wrapper = await widget()
		api.picker.pick.mockImplementation(async () => {
			api.picker.callback([
				{ fileid: 7, path: '/Docs/a.pdf' },
				{ fileid: 9, path: '/Docs/b.pdf' },
			])
		})

		await wrapper.vm.addFromFiles(false)

		expect(api.picker.folders).toBe(false)
		expect(api.saveObject).toHaveBeenCalledWith('agentknowledgebase', {
			...KB,
			sources: [
				{ type: 'file', fileId: 7, path: 'Docs/a.pdf' },
				{ type: 'file', fileId: 9, path: 'Docs/b.pdf' },
			],
		})
	})

	it('adds a picked folder as a folder source', async () => {
		const wrapper = await widget()
		api.picker.pick.mockImplementation(async () =>
			api.picker.callback([{ fileid: 3, path: '/Policies' }]),
		)

		await wrapper.vm.addFromFiles(true)

		expect(api.picker.folders).toBe(true)
		expect(api.saveObject.mock.calls[0][1].sources).toContainEqual({
			type: 'folder',
			fileId: 3,
			path: 'Policies',
		})
	})

	it('saves nothing when the picker is closed without a choice', async () => {
		api.picker.pick.mockRejectedValue(new Error('closed'))
		const wrapper = await widget()

		await wrapper.vm.addFromFiles(false)

		expect(api.saveObject).not.toHaveBeenCalled()
		expect(wrapper.vm.error).toBe('')
	})

	it('removes a source and keeps the others, without their computed state', async () => {
		api.fetchSources.mockResolvedValue({
			sources: [
				FILE,
				{
					type: 'file',
					fileId: 8,
					path: 'b.pdf',
					missing: true,
					onlyYou: true,
				},
			],
			searchAvailable: true,
		})
		const wrapper = await widget()

		await wrapper.vm.remove(0)

		expect(api.saveObject.mock.calls[0][1].sources).toEqual([
			{ type: 'file', fileId: 8, path: 'b.pdf' },
		])
	})

	it('frees the widget when a source cannot be saved', async () => {
		api.saveObject.mockRejectedValue(new Error('denied'))
		const wrapper = await widget()

		await wrapper.vm.remove(0)

		expect(wrapper.vm.busy).toBe(false)
		expect(api.saveObject).toHaveBeenCalledTimes(1)
	})

	it('names a source by its path, its file id or its register and schema', async () => {
		const wrapper = await widget()

		expect(wrapper.vm.sourceName({ type: 'file', path: 'Docs/a.pdf' })).toBe(
			'Docs/a.pdf',
		)
		expect(wrapper.vm.sourceName({ type: 'file', fileId: 12 })).toBe('12')
		expect(
			wrapper.vm.sourceName({ type: 'objects', register: 'r', schema: 's' }),
		).toBe('Objects: r / s')
		expect(wrapper.vm.sourceKey({ type: 'file', fileId: 7 }, 2)).toBe('file-7-2')
	})

	it('describes the indexing state of a source in words', async () => {
		const wrapper = await widget()

		expect(wrapper.vm.stateLabel({ missing: true })).toBe('No longer in Files')
		expect(wrapper.vm.stateLabel({ indexState: 'indexed' })).toBe('Indexed')
		expect(wrapper.vm.stateLabel({ indexState: 'pending' })).toBe(
			'Waiting to be indexed',
		)
		expect(wrapper.vm.stateLabel({ indexState: 'failed' })).toBe(
			'Could not be indexed',
		)
		expect(wrapper.vm.stateLabel({ indexState: 'unsupported' })).toBe(
			'This file type cannot be searched',
		)
		expect(wrapper.vm.stateLabel({ indexState: 'other' })).toBe('')
	})
})

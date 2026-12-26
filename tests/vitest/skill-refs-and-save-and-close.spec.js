/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

import { describe, expect, it, vi } from 'vitest'
import { saveAndClose } from '../../src/modals/saveAndClose.js'
import {
	maturityLevelNames,
	publishedCopyBehind,
	skillOptions,
} from '../../src/utils/skillRefs.js'

/**
 * A stand-in dialog with the mixin's method bound to it.
 *
 * @return {object} The dialog.
 */
function dialog() {
	const vm = {
		saving: false,
		error: 'old',
		$emit: vi.fn(),
		t: (app, text) => text,
	}
	vm.saveAndClose = saveAndClose.methods.saveAndClose.bind(vm)
	return vm
}

describe('skillOptions', () => {
	it('names each uuid from the catalogue and falls back to the uuid', () => {
		const skills = [
			{ uuid: 'a', name: 'Alpha' },
			{ id: 'b', name: 'Beta' },
		]
		expect(skillOptions(['b', 'a', 'z'], skills)).toEqual([
			{ label: 'Beta', value: 'b' },
			{ label: 'Alpha', value: 'a' },
			{ label: 'z', value: 'z' },
		])
	})
})

describe('publishedCopyBehind', () => {
	const base = {
		githubRepo: 'o/r',
		publishedAt: '2026-12-01T00:00:00Z',
		lastAcceptedVersionAt: '2026-12-02T00:00:00Z',
	}

	it('is true only when the accepted version is newer than the published copy', () => {
		expect(publishedCopyBehind(base)).toBe(true)
		expect(
			publishedCopyBehind({
				...base,
				lastAcceptedVersionAt: base.publishedAt,
			}),
		).toBe(false)
	})

	it('is false without a repo, a date, or with an unreadable date', () => {
		expect(publishedCopyBehind({ ...base, githubRepo: '' })).toBe(false)
		expect(publishedCopyBehind({ ...base, publishedAt: null })).toBe(false)
		expect(publishedCopyBehind({ ...base, publishedAt: 'never' })).toBe(false)
		expect(publishedCopyBehind(null)).toBe(false)
	})
})

describe('maturityLevelNames', () => {
	it('lists the seven levels in order', () => {
		const names = maturityLevelNames((app, text) => `${app}:${text}`)
		expect(names).toHaveLength(7)
		expect(names[0]).toBe('hermiq:Anatomy')
		expect(names[6]).toBe('hermiq:AI Workforce')
	})
})

describe('saveAndClose', () => {
	it('emits saved then close on success and clears the error', async () => {
		const vm = dialog()
		await vm.saveAndClose(async () => ({ id: 1 }))
		expect(vm.$emit.mock.calls).toEqual([['saved', { id: 1 }], ['close']])
		expect(vm.error).toBe('')
		expect(vm.saving).toBe(false)
	})

	it('keeps the dialog open with the refusal message on a null result', async () => {
		const vm = dialog()
		await vm.saveAndClose(
			async () => null,
			() => 'refused',
		)
		expect(vm.$emit).not.toHaveBeenCalled()
		expect(vm.error).toBe('refused')
		expect(vm.saving).toBe(false)
	})

	it('keeps the dialog open with the server reason when the save throws', async () => {
		const vm = dialog()
		await vm.saveAndClose(async () => {
			throw Object.assign(new Error('net'), {
				response: { data: { error: 'denied' } },
			})
		})
		expect(vm.$emit).not.toHaveBeenCalled()
		expect(vm.error).toBe('denied')
		expect(vm.saving).toBe(false)
	})
})

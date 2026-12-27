/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * operations-backup-and-restore: the dialog an administrator saves the backup
 * settings from. A save sends the form as whole numbers and closes; a refusal
 * stays open and shows the server's reason; opening again starts from the
 * stored settings.
 *
 * @spec openspec/specs/backup-restore/spec.md#requirement-an-administrator-can-back-up-an-organisations-hermiq-data-to-files-on-a-schedule-req-bkup-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const saveBackupSettings = vi.fn()
vi.mock('../../src/api/backup.js', async () => ({
	...(await vi.importActual('../../src/api/backup.js')),
	saveBackupSettings: (...args) => saveBackupSettings(...args),
}))

const { default: BackupSettingsModal } =
	await import('../../src/modals/BackupSettingsModal.vue')

/**
 * Mount the modal around one prop set, without rendering.
 *
 * @param {object} props The props.
 * @return {object} The wrapper.
 */
function modal(props) {
	return mount(
		{ ...BackupSettingsModal, render: () => null },
		{
			props: { show: true, ...props },
			global: { mocks: { t: (app, text) => text } },
		},
	)
}

describe('BackupSettingsModal', () => {
	beforeEach(() => {
		saveBackupSettings.mockReset()
	})

	it('starts from the stored settings', () => {
		const { vm } = modal({
			settings: {
				enabled: true,
				folder: 'Back-ups',
				hour: 4,
				keep: 7,
				includeSessions: true,
			},
		})

		expect(vm.form).toEqual({
			enabled: true,
			folder: 'Back-ups',
			hour: '4',
			keep: '7',
			includeSessions: true,
		})
	})

	it('saves the form as whole numbers, then reports it and closes', async () => {
		saveBackupSettings.mockResolvedValue({ enabled: true, hour: 3 })
		const wrapper = modal({ settings: null })
		wrapper.vm.form = {
			enabled: true,
			folder: ' Back-ups ',
			hour: '3',
			keep: '10',
			includeSessions: false,
		}

		await wrapper.vm.save()
		await flushPromises()

		expect(saveBackupSettings).toHaveBeenCalledWith({
			enabled: true,
			folder: 'Back-ups',
			hour: 3,
			keep: 10,
			includeSessions: false,
		})
		expect(wrapper.emitted('saved')).toEqual([[{ enabled: true, hour: 3 }]])
		expect(wrapper.emitted('close')).toHaveLength(1)
		expect(wrapper.vm.saving).toBe(false)
		expect(wrapper.vm.error).toBe('')
	})

	it("shows the server's reason for a refusal and stays open", async () => {
		saveBackupSettings.mockRejectedValue({
			response: { data: { error: 'The hour must be between 0 and 23.' } },
		})
		const wrapper = modal({ settings: null })

		await wrapper.vm.save()

		expect(wrapper.vm.error).toBe('The hour must be between 0 and 23.')
		expect(wrapper.emitted('saved')).toBeUndefined()
		expect(wrapper.emitted('close')).toBeUndefined()
		expect(wrapper.vm.saving).toBe(false)
	})

	it('falls back to a plain message when the failure has no reason', async () => {
		saveBackupSettings.mockRejectedValue(new Error('network'))
		const wrapper = modal({ settings: null })

		await wrapper.vm.save()

		expect(wrapper.vm.error).toBe('The backup settings could not be saved.')
		expect(wrapper.emitted('close')).toBeUndefined()
	})

	it('starts again from the stored settings, without the old error, when it opens', async () => {
		saveBackupSettings.mockRejectedValue(new Error('network'))
		const wrapper = modal({ show: false, settings: { enabled: true, hour: 5 } })
		wrapper.vm.form.hour = '9'
		await wrapper.vm.save()
		expect(wrapper.vm.error).not.toBe('')

		await wrapper.setProps({ show: true })

		expect(wrapper.vm.form.hour).toBe('5')
		expect(wrapper.vm.error).toBe('')
	})
})

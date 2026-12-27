/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The "What this will do" dialog of the approvals inbox: a held tool call shows
 * the tool, what it does, how far it reaches and its stored arguments; a held
 * run shows the prompt and the tools the agent may use; approve and deny are
 * offered from the dialog.
 *
 * @spec openspec/specs/human-approval-gate/spec.md#requirement-a-reviewer-sees-what-a-held-action-will-do-req-apprev-001
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/vue', async (importOriginal) => ({
	...(await importOriginal()),
	NcButton: {
		name: 'NcButton',
		props: ['variant'],
		emits: ['click'],
		template:
			'<button :data-variant="variant" @click="$emit(\'click\')"><slot /></button>',
	},
}))
vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('./stubs/nextcloud-vue.js')).CnDialog,
}))

const { default: ApprovalPreviewModal } =
	await import('../../src/modals/ApprovalPreviewModal.vue')

/**
 * Translate by returning the text, as the modal's own `t` mock.
 *
 * @param {string} app The app id.
 * @param {string} text The source text.
 * @return {string} The text.
 */
function t(app, text) {
	return text
}

/**
 * Mount the dialog on an inbox record.
 *
 * @param {object} approval The inbox record, with its `preview`.
 * @return {object} The wrapper.
 */
function open(approval) {
	return mount(ApprovalPreviewModal, {
		props: { approval },
		global: { mocks: { t } },
	})
}

const deletion = {
	prompt: '',
	preview: {
		kind: 'toolcall',
		tools: [
			{
				id: 'files.deleteFile',
				name: 'files.deleteFile',
				effect: 'deletes',
				reach: 'user',
				arguments: { path: '/Archive/2019/old-invoices.pdf' },
			},
		],
	},
}

const weeklyRun = {
	prompt: 'Summarise the supplier mail',
	preview: {
		kind: 'run',
		tools: [
			{
				id: 'files.listFiles',
				name: 'files.listFiles',
				effect: 'reads',
				reach: 'user',
			},
			{
				id: 'mail.sendMail',
				name: 'mail.sendMail',
				effect: 'sends',
				reach: 'external',
			},
		],
	},
}

describe('the approval details dialog', () => {
	it('shows a held deletion with its effect, its reach and the path it would delete', () => {
		const text = open(deletion).text()

		expect(text).toContain('files.deleteFile')
		expect(text).toContain('Deletes')
		expect(text).toContain('Your own files and data')
		expect(text).toContain('/Archive/2019/old-invoices.pdf')
		expect(text).toContain(
			'This tool needs a reviewer before the agent may call it.',
		)
	})

	it('shows a held run with its prompt and each granted tool with its effect and reach', () => {
		const wrapper = open(weeklyRun)
		const text = wrapper.text()

		expect(text).toContain('Summarise the supplier mail')
		expect(text).toContain('This run needs a reviewer before it starts.')
		const tools = wrapper
			.findAll('.approval-preview__tool')
			.map((li) => li.text())
		expect(tools).toHaveLength(2)
		expect(tools[0]).toContain('Reads')
		expect(tools[0]).toContain('Your own files and data')
		expect(tools[1]).toContain('Sends')
		expect(tools[1]).toContain('Outside this Nextcloud')
	})

	it('says so when no tool is named, and never labels an unknown reach as a known one', () => {
		const none = open({ prompt: '', preview: { kind: 'run', tools: [] } })
		expect(none.text()).toContain('No tools are named for this action.')

		const unknown = open({
			prompt: '',
			preview: {
				kind: 'toolcall',
				tools: [
					{ id: 'x.y', name: 'x.y', effect: 'changes', reach: 'galaxy' },
				],
			},
		})
		expect(unknown.text()).toContain('Reach unknown')
	})

	it('offers approve and deny, which the caller answers', async () => {
		const wrapper = open(deletion)
		const buttons = wrapper.findAll('button')
		const labelled = Object.fromEntries(buttons.map((b) => [b.text(), b]))

		await labelled.Approve.trigger('click')
		await labelled.Deny.trigger('click')

		expect(wrapper.emitted('approve')).toHaveLength(1)
		expect(wrapper.emitted('deny')).toHaveLength(1)
	})
})

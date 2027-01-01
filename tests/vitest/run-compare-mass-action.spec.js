// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2027 Conduction B.V.
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import RunCompareMassAction from '../../src/components/runs/RunCompareMassAction.vue'

const t = (_app, text) => text

function mounted(props, query = {}) {
	const router = { push: vi.fn(() => Promise.resolve()) }
	const wrapper = mount(RunCompareMassAction, {
		props,
		global: { mocks: { t, $router: router, $route: { query } }, stubs: { NcButton: { template: '<button @click="$emit(\'click\')"><slot /></button>' } } },
	})
	return { wrapper, router }
}

describe('RunCompareMassAction (declarative-pages-mixed-2-runs)', () => {
	it('opens the two selected runs side by side', async () => {
		const { wrapper, router } = mounted({ count: 2, selectedIds: ['r1', 'r2'] })
		await wrapper.find('button').trigger('click')
		expect(router.push).toHaveBeenCalledWith({ path: '/runs/compare', query: { left: 'r1', right: 'r2' } })
	})

	it('offers nothing for one or three selected runs', () => {
		expect(mounted({ count: 1, selectedIds: ['r1'] }).wrapper.find('button').exists()).toBe(false)
		expect(mounted({ count: 3, selectedIds: ['r1', 'r2', 'r3'] }).wrapper.find('button').exists()).toBe(false)
	})

	it('pairs one selected run with the run from a run-history link', async () => {
		const { wrapper, router } = mounted({ count: 1, selectedIds: ['r2'] }, { compareWith: 'r9' })
		await wrapper.find('button').trigger('click')
		expect(router.push).toHaveBeenCalledWith({ path: '/runs/compare', query: { left: 'r9', right: 'r2' } })
	})
})

// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2027 Conduction B.V.
import { mount, RouterLinkStub } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import RunAgentCell from '../../src/components/runs/RunAgentCell.vue'

function mounted(row) {
	return mount(RunAgentCell, { props: { row }, global: { stubs: { RouterLink: RouterLinkStub } } })
}

describe('RunAgentCell (declarative-pages-mixed-2-runs)', () => {
	it('links the agent to its detail page', () => {
		const link = mounted({ agentId: 'a1', agentName: 'Reporter' }).findComponent(RouterLinkStub)
		expect(link.props('to')).toBe('/agents/a1')
		expect(link.text()).toBe('Reporter')
	})

	it('shows the name without a link when the run names no agent', () => {
		const wrapper = mounted({ agentName: 'Gone' })
		expect(wrapper.findComponent(RouterLinkStub).exists()).toBe(false)
		expect(wrapper.text()).toBe('Gone')
	})
})

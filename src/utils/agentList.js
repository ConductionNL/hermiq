// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// The agent list for pickers: every agent the reader may see, or an empty
// list when the read fails (a picker then shows no options rather than an error).

import { useAgentStore } from '../store/store.js'

/**
 * Read the agents for a picker.
 *
 * @return {Promise<Array<object>>} The agents, or `[]` when the read fails.
 * @spec openspec/changes/delivery-public-web-chat/specs/public-chat-channel/spec.md#requirement-an-organisation-admin-declares-a-public-chat-channel-req-pubchat-001
 */
export async function fetchAgentList() {
	try {
		const store = useAgentStore()
		store.registerObjectType('agent', 'agent', 'hermiq')
		const agents = await store.fetchCollection('agent')
		return Array.isArray(agents) ? agents : []
	} catch {
		return []
	}
}

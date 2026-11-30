/**
 * The Vue half of the agent integration leaf (see integration-leaf.js): Vue and
 * the two leaf components, loaded when a host first mounts the leaf rather than
 * on every Nextcloud page.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @spec openspec/changes/agent-leaf-on-demand/specs/agent-leaf-on-demand/spec.md
 */

import { createApp } from 'vue'
import CnAgentChatTab from './components/CnAgentChatTab/CnAgentChatTab.vue'
import CnAgentRunsWidget from './components/CnAgentRunsWidget/CnAgentRunsWidget.vue'

/**
 * Surfaces that render the per-object run-history widget rather than the chat.
 * The host forwards `surface` on the mount props (CnLeafMountHost): the object
 * sidebar tab carries `single-entity` (hermiq#44's blank surface → the chat),
 * while the detail-page and dashboard widget grids carry these.
 *
 * @type {string[]}
 */
const WIDGET_SURFACES = ['detail-page', 'app-dashboard', 'user-dashboard']

/**
 * Pick the root component for a mount, off the host-forwarded `surface`.
 *
 * @param {string} [surface] The render surface the host is mounting into.
 * @return {object} The Vue component to root at the element.
 */
export function componentForSurface(surface) {
	return WIDGET_SURFACES.includes(surface) ? CnAgentRunsWidget : CnAgentChatTab
}

/**
 * Root Hermiq's own Vue 3 app at the host-owned element, with the forwarded
 * object context as root props.
 *
 * @param {Element} el    Host-owned container element.
 * @param {object}  props Forwarded context: { register, schema, objectId, surface, … }.
 * @return {import('vue').App} The mounted app.
 * @spec openspec/changes/agent-leaf-on-demand/specs/agent-leaf-on-demand/spec.md
 */
export function mountLeaf(el, props) {
	const app = createApp(componentForSurface(props && props.surface), {
		...(props || {}),
	})
	app.mount(el)
	return app
}

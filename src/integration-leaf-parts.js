// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

/**
 * The parts of the agent render leaf that only a mount needs: Vue and the two
 * root components. integration-leaf.js loads this as an async chunk on the first
 * mount, so the bundle every Nextcloud page carries stays a registration only.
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
 * Create the Vue 3 app for one mount.
 *
 * @param {string} [surface] The render surface the host is mounting into.
 * @param {object} rootProps The forwarded object context, as root props.
 * @return {object} The app, not yet mounted.
 */
export function createLeafApp(surface, rootProps) {
	return createApp(componentForSurface(surface), rootProps)
}

// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Webpack entry-point for the Nextcloud admin app-settings panel
// (Admin > Administration settings > Hermiq). This is DISTINCT
// from the manifest's `type: "settings"` page, which lives inside
// the SPA at `/settings` and is rendered by CnSettingsPage.
//
// Nextcloud's admin app-settings is a tiny standalone Vue mount into
// `#hermiq-settings` (see `templates/settings/admin.php`). Most
// new apps drive the entire settings story from the manifest's
// CnSettingsPage with `version-info` / `register-mapping` widgets and
// can simplify or remove this entry-point. It stays in the template
// because the Nextcloud admin section is the canonical place for
// "before the app boots" config (e.g. an app's OR register binding).

import {
	loadTranslations,
	translatePlural as n,
	translate as t,
} from '@nextcloud/l10n'
import { createApp } from 'vue'
import AdminRoot from './views/AdminRoot.vue'
import pinia from './pinia.js'

// Vue 3 (ADR-066): mirror main.js — global t/n move from Vue.mixin to
// app.config.globalProperties, and pinia installs via app.use instead of
// PiniaVuePlugin (Vue-2 only). @vue/compat removed: hermiq is
// compat-construct-free and the published nextcloud-vue dist is
// pre-compiled against real Vue 3.

/**
 * Mount the admin settings app.
 */
function mountAdmin() {
	const app = createApp(AdminRoot)
	app.config.globalProperties.t = t
	app.config.globalProperties.n = n
	app.use(pinia)
	app.mount('#hermiq-settings')
}

// @nextcloud/l10n 4 dropped the callback of loadTranslations: it returns a
// promise. Mount once it settles, also when the catalogue cannot load, so the
// page shows English instead of staying empty.
loadTranslations('hermiq').then(mountAdmin, mountAdmin)

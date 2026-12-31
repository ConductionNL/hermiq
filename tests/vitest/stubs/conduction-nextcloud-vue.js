/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @conduction/nextcloud-vue for specs that do not vi.mock it: the real package
 * pulls @nextcloud/vue's CSS, which jsdom cannot load. Specs that need more of
 * the library keep mocking it themselves.
 */

export { CnDialog } from './nextcloud-vue.js'

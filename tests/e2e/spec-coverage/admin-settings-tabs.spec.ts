/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * E2E coverage for the admin page in tabs (admin-settings-tabs, board
 * HmAdmin): General, Assistants, Runs, Web research, Integrations, Backups.
 *
 *   @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-2.1
 *   @spec openspec/specs/admin-settings-page/spec.md
 *
 * The admin settings page is admin-only, so this spec uses the admin session
 * the project's storage state carries. It changes nothing.
 */

import { expect, test } from '@playwright/test'
import { dismissTour } from './_fixtures.ts'

const PAGE = '/index.php/settings/admin/hermiq'

test.describe('Admin page in tabs', () => {
	// @e2e admin-settings-page::the-page-opens-on-general
	test('the page opens on General with the version card first', async ({
		page,
	}) => {
		await page.goto(PAGE, { waitUntil: 'domcontentloaded' })
		await dismissTour(page)
		const strip = page.getByTestId('cn-admin-settings-tabs')
		await expect(strip).toBeVisible({ timeout: 30_000 })
		const tabs = strip.getByRole('tab')
		await expect(tabs).toHaveCount(6)
		await expect(tabs.first()).toHaveAttribute('aria-selected', 'true')
		await expect(page.locator('#section-ai-provider')).toBeVisible()
		await expect(page.locator('#section-organisation-credentials')).toHaveCount(
			1,
		)
		// The sections of the other tabs are not mounted.
		await expect(page.locator('#section-trace-export')).toHaveCount(0)
		await expect(page.locator('#section-backups')).toHaveCount(0)
	})

	// @e2e admin-settings-page::a-link-opens-the-runs-tab
	test('a link opens the Runs tab', async ({ page }) => {
		await page.goto(`${PAGE}#runs`, { waitUntil: 'domcontentloaded' })
		await dismissTour(page)
		const strip = page.getByTestId('cn-admin-settings-tabs')
		await expect(strip).toBeVisible({ timeout: 30_000 })
		await expect(strip.getByRole('tab').nth(2)).toHaveAttribute(
			'aria-selected',
			'true',
		)
		await expect(page.locator('#section-trace-export')).toBeVisible()
		await expect(page.locator('.code-sandbox').first()).toBeVisible()
		await expect(page.locator('#section-ai-provider')).toHaveCount(0)
	})

	// @e2e admin-settings-page::each-section-has-one-tab
	test('opening a tab puts it in the address and a reload keeps it', async ({
		page,
	}) => {
		await page.goto(PAGE, { waitUntil: 'domcontentloaded' })
		await dismissTour(page)
		const strip = page.getByTestId('cn-admin-settings-tabs')
		await expect(strip).toBeVisible({ timeout: 30_000 })
		await strip.getByRole('tab').nth(5).click()
		await expect(page.locator('#section-backups')).toBeVisible()
		await expect(page).toHaveURL(/#backups$/)
		await page.reload()
		await expect(page.locator('#section-backups')).toBeVisible({
			timeout: 30_000,
		})

		// A link to another tab's fragment opens that tab in place.
		await page.evaluate(() => {
			window.location.hash = 'research'
		})
		await expect(page.locator('#section-web-research')).toBeVisible()
		await expect(page.locator('#section-backups')).toHaveCount(0)

		await page.evaluate(() => {
			window.location.hash = 'integrations'
		})
		await expect(page.locator('#section-remote-agents')).toBeVisible()
	})
})

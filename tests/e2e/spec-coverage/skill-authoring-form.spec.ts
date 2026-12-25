/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Skill authoring form e2e (skills-catalog): the Skills page mounts the purpose-built
 * SkillFormModal for create and edit (not the generic dialog), a hand-written skill
 * persists active and owned by its author, an edit keeps the fields the form does not
 * surface, and a pasted agentskills.io package is split into frontmatter and body.
 *
 *     NEXTCLOUD_URL=http://localhost:8080 NC_USER=admin NC_PASS=admin \
 *       npx playwright test -c tests/e2e/spec-coverage/playwright.config.ts skill-authoring-form
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	deleteObject,
	dismissTour,
	harvestToken,
	jsonHeaders,
	OR_API,
	seedObject,
	TEST_PREFIX,
} from './_fixtures.ts'

const SKILLS_URL = '/index.php/apps/hermiq/skills'

/**
 * Read one skill back through the object API.
 *
 * @param page  The Playwright page (its request context carries the session).
 * @param token The CSRF request-token.
 * @param id    The skill id.
 * @return The stored skill payload.
 */
async function readSkill(
	page: Page,
	token: string,
	id: string,
): Promise<Record<string, any>> {
	const res = await page.request.get(`${OR_API}/objects/hermiq/agentskill/${id}`, {
		headers: jsonHeaders(token),
	})
	expect(res.ok(), `read skill HTTP ${res.status()}`).toBeTruthy()
	return res.json()
}

/**
 * Find the skills created through the form by their (unique) name.
 *
 * @param page  The Playwright page.
 * @param token The CSRF request-token.
 * @param name  The skill name typed into the form.
 * @return The matching stored skills.
 */
async function findSkillsByName(
	page: Page,
	token: string,
	name: string,
): Promise<Array<Record<string, any>>> {
	const res = await page.request.get(
		`${OR_API}/objects/hermiq/agentskill?_limit=200&_search=${encodeURIComponent(name)}`,
		{ headers: jsonHeaders(token) },
	)
	expect(res.ok(), `list skills HTTP ${res.status()}`).toBeTruthy()
	const body = await res.json()
	const rows: Array<Record<string, any>> = body.results ?? body
	return rows.filter((r) => r.name === name)
}

/**
 * Open the skills page and wait for its list to render.
 *
 * @param page The Playwright page.
 */
async function openSkills(page: Page): Promise<void> {
	await page.goto(SKILLS_URL, { waitUntil: 'domcontentloaded' })
	await dismissTour(page)
	await expect(page.getByRole('button', { name: 'Add Skill' })).toBeVisible({
		timeout: 30_000,
	})
}

/**
 * Open the form for an existing skill through the row's context menu.
 *
 * @param page The Playwright page, on the skills list.
 * @param name The skill name.
 */
async function openEditForm(page: Page, name: string): Promise<void> {
	const row = page.locator('tr', { hasText: name })
	await expect(row).toBeVisible({ timeout: 30_000 })
	await row.click({ button: 'right' })
	await page.getByRole('menuitem', { name: 'Edit' }).click()
	await expect(page.getByRole('dialog', { name: 'Edit skill' })).toBeVisible({
		timeout: 20_000,
	})
}

test.describe('skill authoring form (skills-catalog)', () => {
	let token = ''
	const created: string[] = []

	test.beforeEach(async ({ page }) => {
		token = await harvestToken(page)
	})

	test.afterEach(async ({ page }) => {
		for (const id of created.splice(0)) {
			await deleteObject(page.request, token, 'agentskill', id)
		}
	})

	// @e2e openspec/specs/skills-catalog/spec.md#opening-add-skill-mounts-the-markdown-form-not-the-generic-dialog
	test('Add Skill opens the markdown authoring form and not the generic dialog', async ({
		page,
	}) => {
		await openSkills(page)
		await page.getByRole('button', { name: 'Add Skill' }).click()

		const dialog = page.getByRole('dialog', { name: 'Create skill' })
		await expect(dialog).toBeVisible({ timeout: 20_000 })
		// A markdown editor for the body and text fields for the rest.
		await expect(
			dialog.getByTestId('cn-markdown-textarea').first(),
		).toBeVisible()
		await expect(dialog.getByLabel('Name', { exact: true })).toBeVisible()
		await expect(dialog.getByLabel('Description', { exact: true })).toBeVisible()
		await expect(dialog.getByLabel('Frontmatter (YAML)')).toBeVisible()
		// The dedicated form is the only dialog; the generic schema-driven one is not shown.
		await expect(page.getByRole('dialog')).toHaveCount(1)
		await expect(page.locator('.skill-form')).toHaveCount(1)
	})

	// @e2e openspec/specs/skills-catalog/spec.md#editing-an-existing-skill-opens-the-same-form-pre-filled
	test('editing a skill opens the same form pre-filled with its fields and files', async ({
		page,
	}) => {
		const name = `${TEST_PREFIX}-prefill-skill`
		const seeded = await seedObject(page.request, token, 'agentskill', {
			name,
			description: 'Prefill description',
			frontmatter: 'version: 2.4.1',
			body: 'Prefill body text',
			state: 'active',
			files: [{ name: 'reference.md', content: 'Prefill reference content' }],
		})
		created.push(seeded.id)

		await openSkills(page)
		await openEditForm(page, name)

		const dialog = page.getByRole('dialog', { name: 'Edit skill' })
		await expect(dialog.getByLabel('Name', { exact: true })).toHaveValue(name)
		await expect(dialog.getByLabel('Description', { exact: true })).toHaveValue(
			'Prefill description',
		)
		await expect(dialog.getByLabel('Frontmatter (YAML)')).toHaveValue(
			'version: 2.4.1',
		)
		await expect(dialog.getByTestId('cn-markdown-textarea').first()).toHaveValue(
			'Prefill body text',
		)
		// The files editor shows each { name, content }.
		await expect(dialog.getByLabel('File name', { exact: true })).toHaveValue(
			'reference.md',
		)
		await expect(dialog.getByTestId('cn-markdown-textarea').nth(1)).toHaveValue(
			'Prefill reference content',
		)
		// Edit mode does not offer the paste-a-package affordance.
		await expect(
			dialog.getByText('Or paste a full agentskills.io package'),
		).toHaveCount(0)
	})

	// @e2e openspec/specs/skills-catalog/spec.md#writing-a-new-skill-by-hand-persists-it-via-the-existing-path
	test('a hand-written skill is saved active and owned by the author', async ({
		page,
	}) => {
		const name = `${TEST_PREFIX}-by-hand`
		await openSkills(page)
		await page.getByRole('button', { name: 'Add Skill' }).click()
		const dialog = page.getByRole('dialog', { name: 'Create skill' })
		await expect(dialog).toBeVisible({ timeout: 20_000 })

		await dialog.getByLabel('Name', { exact: true }).fill(name)
		await dialog.getByLabel('Frontmatter (YAML)').fill('version: 0.3.0')
		await dialog
			.getByTestId('cn-markdown-textarea')
			.first()
			.fill('Typed by hand body.')
		await dialog.getByRole('button', { name: 'Save' }).click()
		await expect(dialog).toBeHidden({ timeout: 20_000 })

		await expect
			.poll(async () => (await findSkillsByName(page, token, name)).length, {
				timeout: 20_000,
			})
			.toBe(1)
		const [stored] = await findSkillsByName(page, token, name)
		created.push(String(stored.id ?? stored['@self']?.id))
		expect(stored.state).toBe('active')
		expect(stored.createdBy).toBe('admin')
		expect(stored.frontmatter).toContain('version: 0.3.0')
		expect(stored.body).toContain('Typed by hand body.')
	})

	// @e2e openspec/specs/skills-catalog/spec.md#editing-preserves-fields-the-form-does-not-surface
	test('editing only the body keeps the install association and provenance', async ({
		page,
	}) => {
		const name = `${TEST_PREFIX}-preserve-skill`
		const agentId = '11111111-2222-4333-8444-555555555555'
		const seeded = await seedObject(page.request, token, 'agentskill', {
			name,
			description: 'Preserve description',
			frontmatter: 'version: 1.0.0',
			body: 'Original preserve body',
			state: 'active',
			source: 'hub',
			githubOwner: 'conductionnl',
			githubRepo: 'preserve-skill',
			installedOn: [agentId],
		})
		created.push(seeded.id)

		await openSkills(page)
		await openEditForm(page, name)
		const dialog = page.getByRole('dialog', { name: 'Edit skill' })
		await dialog
			.getByTestId('cn-markdown-textarea')
			.first()
			.fill('Edited preserve body')
		await dialog.getByRole('button', { name: 'Save' }).click()
		await expect(dialog).toBeHidden({ timeout: 20_000 })

		await expect
			.poll(async () => (await readSkill(page, token, seeded.id)).body, {
				timeout: 20_000,
			})
			.toBe('Edited preserve body')
		const after = await readSkill(page, token, seeded.id)
		expect(after.installedOn).toEqual([agentId])
		expect(after.githubOwner).toBe('conductionnl')
		expect(after.githubRepo).toBe('preserve-skill')
		expect(after.source).toBe('hub')
		expect(after.state).toBe('active')
		expect(after.name).toBe(name)
		expect(after.description).toBe('Preserve description')
	})

	// @e2e openspec/specs/skills-catalog/spec.md#pasting-a-fenced-package-populates-the-two-fields
	test('pasting a fenced package fills the frontmatter and the body fields', async ({
		page,
	}) => {
		const name = `${TEST_PREFIX}-pasted`
		const pkg = `---\nname: ${name}\ndescription: Pasted description\nversion: 9.8.7\n---\nPasted package body line.\n`
		await openSkills(page)
		await page.getByRole('button', { name: 'Add Skill' }).click()
		const dialog = page.getByRole('dialog', { name: 'Create skill' })
		await expect(dialog).toBeVisible({ timeout: 20_000 })

		await dialog
			.getByLabel('Package (starts with a --- frontmatter fence)')
			.fill(pkg)
		await dialog
			.getByRole('button', { name: 'Split into frontmatter + body' })
			.click()

		const form = page.getByRole('dialog')
		// The server's serializer splits it: the leading fence populates the
		// frontmatter and the remainder the body, never one opaque blob.
		await expect(form.getByLabel('Name', { exact: true })).toHaveValue(name, {
			timeout: 20_000,
		})
		await expect(form.getByLabel('Frontmatter (YAML)')).toHaveValue(
			/version: 9\.8\.7/,
		)
		await expect(form.getByLabel('Frontmatter (YAML)')).not.toHaveValue(
			/Pasted package body line/,
		)
		await expect(form.getByTestId('cn-markdown-textarea').first()).toHaveValue(
			/Pasted package body line\./,
		)
		await expect(
			form.getByTestId('cn-markdown-textarea').first(),
		).not.toHaveValue(/---/)

		for (const row of await findSkillsByName(page, token, name)) {
			created.push(String(row.id ?? row['@self']?.id))
		}
	})
})

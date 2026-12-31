#!/usr/bin/env node
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// registry.spec.js — structural validation for src/registry.js.
//
// Usage:
//   node tests/registry.spec.js
//
// Exit codes:
//   0 — registry has all required kinds represented and each entry has the
//       required metadata for its kind.
//   1 — one or more required kinds are missing, or an entry is missing
//       required metadata.
//
// kind: "widget" is deliberately NOT required (hydra ADR-049, Decision 5):
// the scaffold ships ZERO custom widgets — dashboard lists and KPI cards are
// built-in manifest widgets (object-table / stats-block). When a consumer
// app does add a kind: "widget" entry, it MUST carry a `_note` justifying
// why no built-in widget fits (mirrors hydra gate 29,
// hydra-gate-custom-widget-ratchet).
//
// kind: "modal" and kind: "cell-renderer" are likewise NOT required as of
// remove-scaffold-leftovers: the scaffold's demo `example-modal` /
// `status-badge` entries were removed as dead code tied to the deleted
// `example` schema. Hermiq's real modals (AgentFormModal, ScheduleFormModal,
// LlmProviderModal, WebhookSecretDialog, …) are directly embedded in their
// owning `type: "custom"` page components (ADR-004 modal-isolation only
// requires a modal live in its own src/modals/ file, imported by its parent —
// it does NOT require registry-mediated `open-modal` action wiring), and no
// schema currently needs a custom cell-renderer over the built-in object
// table. A future manifest action of type "open-modal", or a schema needing
// bespoke cell rendering, would re-populate these kinds.
//
// This is a Node CJS script (no transpilation), consistent with the existing
// validate-manifest.js / validate-register.js pattern. It uses the
// module-shimming technique from validate-manifest.js: Vue SFCs cannot be
// required without a Vue loader, so the script validates the JS metadata
// (kind, defaultSize, etc.) without instantiating the Vue components.

'use strict'

const fs = require('fs')
const path = require('path')
const vm = require('vm')

const REPO_ROOT = path.resolve(__dirname, '..')
const REGISTRY_PATH = path.join(REPO_ROOT, 'src', 'registry.js')

// All kinds the registry may carry. kind: "widget", "modal" and
// "cell-renderer" are valid but NOT required — see the header comment above.
const VALID_KINDS = ['widget', 'modal', 'page', 'form-field', 'cell-renderer']
const REQUIRED_KINDS = ['page', 'form-field']

// Required metadata fields per kind (mirrors CnAppRoot registry validation).
const KIND_REQUIRED_META = {
	widget: ['defaultSize', 'minSize', 'maxSize', 'allowedSlots', 'propsSchema'],
	modal: ['propsSchema'],
	page: [],
	'form-field': ['appliesTo'],
	'cell-renderer': ['appliesTo'],
}

/**
 * Parse the registry.js ES module source into a plain JS object.
 *
 * Strategy: replace ES module syntax with CJS-compatible stubs so we can
 * evaluate the metadata portion without requiring a Webpack/Babel pipeline.
 * Vue SFC imports are stubbed with a plain object { __vueStub: true }.
 * The `export default { ... }` is extracted and the object literal is eval'd
 * as a module.exports assignment.
 *
 * @param {string} srcPath Absolute path to registry.js
 * @return {object} Parsed registry object (component values are stubs)
 */
function parseRegistry(srcPath) {
	let src = fs.readFileSync(srcPath, 'utf8')

	// 1. Replace all import statements with a stub assignment so the
	//    required-but-unavailable .vue files don't cause require() to throw.
	//    Handles both single-line and inline forms:
	//      import Foo from './foo.vue'
	//    Becomes:
	//      const Foo = { __vueStub: true }
	//    NAMED imports first — `import { A, B as C } from 'x'`. The default-import
	//    pattern below matches `import Foo from`, where `\w+` cannot match `{ ... }`,
	//    so a named import survived the rewrite intact and `vm.runInNewContext`
	//    rejected the WHOLE file with "Cannot use import statement outside a
	//    module" — a parse error that names neither the import nor the line.
	//
	//    There were none until the registry began importing a shared component
	//    (CnFlowSidebar) from @conduction/nextcloud-vue rather than declaring its
	//    own. The stub is the same: this spec reads the registry's METADATA, and
	//    never calls a component. The stub is callable because the registry also
	//    imports lazyComponent and calls it once per entry.
	src = src.replace(
		/import\s+\{([^}]+)\}\s+from\s+['"][^'"]+['"]/g,
		(_, names) => {
			return names
				.split(',')
				.map((n) =>
					n
						.trim()
						.split(/\s+as\s+/)
						.pop()
						.trim(),
				)
				.filter(Boolean)
				.map(
					(n) =>
						`const ${n} = Object.assign(() => ({ __vueStub: true }), { __vueStub: true })`,
				)
				.join('; ')
		},
	)

	src = src.replace(/import\s+(\w+)\s+from\s+['"][^'"]+['"]/g, (_, name) => {
		return `const ${name} = { __vueStub: true }`
	})

	// 2. Replace `export default {` with `module.exports = {`
	src = src.replace(/export default \{/, 'module.exports = {')

	// 3. Evaluate in a sandboxed context.
	const sandbox = {
		module: { exports: {} },
		require: () => ({}), // stub any stray require() calls
		console,
	}
	try {
		vm.runInNewContext(src, sandbox)
	} catch (err) {
		throw new Error(`Failed to evaluate registry.js: ${err.message}`, {
			cause: err,
		})
	}
	return sandbox.module.exports
}

/**
 * Validate one registry entry.
 *
 * @param {string} key The entry's key.
 * @param {*} entry The entry.
 * @return {{kind: string|null, errors: string[]}} The entry's kind when it is a valid one, and the violations.
 */
function checkEntry(key, entry) {
	if (!entry || typeof entry !== 'object') {
		return { kind: null, errors: [`entry "${key}": must be an object`] }
	}

	const kind = entry.kind
	if (typeof kind !== 'string' || kind.length === 0) {
		return {
			kind: null,
			errors: [`entry "${key}": missing required "kind" field`],
		}
	}

	if (!VALID_KINDS.includes(kind)) {
		return {
			kind: null,
			errors: [
				`entry "${key}": unknown kind "${kind}" (must be one of: ${VALID_KINDS.join(', ')})`,
			],
		}
	}

	return {
		kind,
		errors: [...requiredFieldErrors(key, entry), ...appliesToErrors(key, entry)],
	}
}

/**
 * The component and the kind-specific metadata fields an entry must carry.
 *
 * @param {string} key The entry's key.
 * @param {object} entry The entry, of a valid kind.
 * @return {string[]} The violations.
 */
function requiredFieldErrors(key, entry) {
	const errors = []
	const kind = entry.kind

	// Validate component is present (but we only check it's set, since the
	// value is a stubbed Vue object during this parse step)
	if (!entry.component) {
		errors.push(
			`entry "${key}" (kind=${kind}): missing required "component" field`,
		)
	}

	// Validate kind-specific required metadata fields
	const requiredMeta = KIND_REQUIRED_META[kind] || []
	for (const field of requiredMeta) {
		if (entry[field] === undefined) {
			errors.push(
				`entry "${key}" (kind=${kind}): missing required metadata field "${field}"`,
			)
		}
	}

	// Extra: widget entries need a _note justifying why no built-in widget
	// fits (ADR-049 built-in-first rule; mirrors hydra gate 29)
	if (
		kind === 'widget'
		&& (typeof entry._note !== 'string' || entry._note.trim().length === 0)
	) {
		errors.push(
			`entry "${key}" (kind=widget): missing "_note" — custom widgets require a justification why no built-in widget (object-table, stats-block, …) fits (hydra ADR-049)`,
		)
	}

	return errors
}

/**
 * appliesTo rules: a form-field names a format or property, a cell-renderer
 * names a schema and a property.
 *
 * @param {string} key The entry's key.
 * @param {object} entry The entry, of a valid kind.
 * @return {string[]} The violations.
 */
function appliesToErrors(key, entry) {
	const applies = entry.appliesTo
	if (!applies || typeof applies !== 'object') return []
	if (entry.kind === 'form-field' && !applies.format && !applies.property) {
		return [
			`entry "${key}" (kind=form-field): appliesTo must have "format" or "property"`,
		]
	}
	if (entry.kind === 'cell-renderer' && (!applies.schema || !applies.property)) {
		return [
			`entry "${key}" (kind=cell-renderer): appliesTo must have "schema" and "property"`,
		]
	}
	return []
}

function main() {
	if (!fs.existsSync(REGISTRY_PATH)) {
		console.error(`[registry.spec] registry not found: ${REGISTRY_PATH}`)
		process.exit(1)
	}

	console.log(`[registry.spec] registry: ${REGISTRY_PATH}`)

	let registry
	try {
		registry = parseRegistry(REGISTRY_PATH)
	} catch (err) {
		console.error(`[registry.spec] parse error: ${err.message}`)
		process.exit(1)
	}

	const entries = Object.entries(registry)
	console.log(`[registry.spec] entries: ${entries.length}`)

	const errors = []
	const foundKinds = new Set()

	for (const [key, entry] of entries) {
		const checked = checkEntry(key, entry)
		errors.push(...checked.errors)
		if (checked.kind !== null) foundKinds.add(checked.kind)
	}

	// Check all required kinds are represented (widget is deliberately optional)
	for (const kind of REQUIRED_KINDS) {
		if (!foundKinds.has(kind)) {
			errors.push(
				`missing kind: no entry with kind="${kind}" found in registry`,
			)
		}
	}

	if (errors.length === 0) {
		console.log(
			`[registry.spec] required kinds present: ${[...foundKinds].sort().join(', ')}`,
		)
		console.log(
			`[registry.spec] custom kind="widget" entries: ${entries.filter(([, e]) => e && e.kind === 'widget').length} (scaffold target: 0 — ADR-049)`,
		)
		console.log('[registry.spec] registry validation: PASS (0 errors)')
		process.exit(0)
	}

	console.error('[registry.spec] registry validation: FAIL')
	for (const err of errors) console.error(`  - ${err}`)
	process.exit(1)
}

main()

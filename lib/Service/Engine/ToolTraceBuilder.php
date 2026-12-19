<?php

/**
 * Hermiq ToolTraceBuilder.
 *
 * The trace record of a facade tool call: artefact, target and redacted arguments.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/ai-oversight/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use OCA\Hermiq\Mcp\CodeSandboxToolDescriptors;
use OCA\Hermiq\Mcp\CustomToolDescriptors;
use OCA\Hermiq\Service\CodeSandbox\CodeRunTrace;
use OCA\Hermiq\Service\CodeSandbox\ToolInstallTrace;
use OCA\Hermiq\Service\ComputerUse\ComputerActionRecord;
use OCA\Hermiq\Service\RedactionService;

/**
 * Builds the trace record of a facade tool call.
 *
 * @spec openspec/specs/ai-oversight/spec.md
 */
final class ToolTraceBuilder {

	/**
	 * The two web-research-tool ids whose trace step carries an additional redacted
	 * `target` (see class docblock and `resolveWebResearchTarget()`).
	 *
	 * @var array<int, string>
	 */
	private const WEB_RESEARCH_TOOL_IDS = ['hermiq.webSearch', 'hermiq.webFetch'];

	/**
	 * The maximum characters of a `webSearch` query recorded as its trace target —
	 * a defensive bound against trace bloat, not a spec requirement (a search query
	 * is not itself a URL, so there is no host+path to reduce it to).
	 *
	 * @var int
	 */
	private const MAX_SEARCH_QUERY_TARGET_LENGTH = 200;

	/**
	 * Constructor.
	 *
	 * @param RedactionService|null $redactionService Redacts text and arguments; null redacts everything.
	 */
	public function __construct(
		private readonly ?RedactionService $redactionService = null,
	) {
	}//end __construct()

	/**
	 * The `endStep()` `$extra` payload for `$name`'s trace step — `['target' =>
	 * ...]` for exactly `hermiq.webSearch`/`hermiq.webFetch` (web-research-tool),
	 * empty for every other tool (zero behavior change).
	 *
	 * @param string $toolId The LLPhant-side function name.
	 * @param array{arguments: array<string, mixed>, result?: mixed, approvalId?: string|null} $call The call:
	 *        its decoded arguments object; the facade's decoded tool result, from which an `artefact`
	 *        descriptor is lifted when the tool produced one (ADR-088) — read from the RESULT because a
	 *        newly created artefact has no id until the write returns; and the approval the call ran
	 *        under, if any.
	 *
	 * @return array<string, mixed> `['target' => string]` and/or `['artefact' => ...]`, or `[]`.
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-the-run-records-actions-and-never-stores-screenshots-req-computer-004
	 * @spec openspec/specs/agent-workspace/spec.md#scenario-an-agent-installs-csvkit
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CustomToolDescriptors is used through its static API (a pure
	 * helper or named constructor) with no state to inject.
	 */
	public function traceExtra(string $toolId, array $call): array {
		$arguments = $call['arguments'];
		$result = $call['result'] ?? null;
		$approvalId = $call['approvalId'] ?? null;
		// Tools-browser-and-computer-use D6: machine, action, coordinates, redacted
		// text and approval id; a screenshot only as its hash and size.
		$computer = ComputerActionRecord::traceExtra(
			toolId: $toolId,
			arguments: $arguments,
			result: $result,
			approvalId: $approvalId,
			redact: $this->redactText(...)
		);
		if ($computer !== []) {
			return array_merge($this->resolveArtefactDescriptor(result: $result), $computer);
		}

		// ADR-088 §3: a write must be recorded with the identity of the artefact
		// it produced, or the oversight surface can say a tool succeeded without
		// saying on WHAT — a record an overseer cannot follow to the thing that
		// changed. Read from the RESULT, not the arguments, because the id of a
		// newly created artefact does not exist until the write returns.
		//
		// Deliberately app-agnostic: any tool from any app that returns an
		// `artefact` descriptor gets it recorded, so DocuDesk's document tools
		// need no change here. Only `type` and `id` are lifted, and only as
		// scalars — the no-content rule is enforced by the shape, not by trusting
		// each tool to omit content.
		$artefact = $this->resolveArtefactDescriptor(result: $result);

		return $this->toolSpecificExtra(call: ['toolId' => $toolId, 'arguments' => $arguments, 'result' => $result], artefact: $artefact);
	}//end traceExtra()

	/**
	 * The trace extra of a custom tool, a code run, an install or a web-research call, on top of
	 * the artefact descriptor; the artefact descriptor alone for any other tool.
	 *
	 * @param array{toolId: string, arguments: array<string, mixed>, result: mixed} $call     The dotted tool id, the call's arguments and its result.
	 * @param array<string, mixed>                                                   $artefact The artefact descriptor lifted from the result.
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CustomToolDescriptors, CodeRunTrace and ToolInstallTrace are used
	 * through their static API (pure helpers) with no state to inject.
	 */
	private function toolSpecificExtra(array $call, array $artefact): array {
		$toolId = $call['toolId'];
		$result = $call['result'];
		// A custom tool's step names the tool, its version and what it called
		// (tools-custom-tools-without-code REQ-CUSTOOL-004).
		if (CustomToolDescriptors::slugOf(toolId: $toolId) !== null) {
			return array_merge($artefact, $this->customToolTrace(toolId: $toolId, result: $result));
		}

		// The tools-code-sandbox D6 record: the code, its limits and outcome, outputs capped and redacted.
		if ($toolId === CodeSandboxToolDescriptors::RUN_CODE) {
			return array_merge($artefact, CodeRunTrace::extra(arguments: $call['arguments'], result: $result, redaction: $this->redactionService));
		}

		// An install records the package, its version and the layer's hash
		// (tools-agent-workspace-and-installed-tools D4).
		if ($toolId === CodeSandboxToolDescriptors::INSTALL_TOOL) {
			return array_merge($artefact, ToolInstallTrace::extra(result: $result));
		}

		return $this->withWebResearchTarget(call: ['toolId' => $toolId, 'arguments' => $call['arguments']], artefact: $artefact);
	}//end toolSpecificExtra()

	/**
	 * The trace extra with a web-research tool's target added; unchanged for any other tool,
	 * or when the target cannot be resolved.
	 *
	 * @param array{toolId: string, arguments: array<string, mixed>} $call     The dotted tool id and the call's arguments.
	 * @param array<string, mixed>                                   $artefact The trace extra so far.
	 *
	 * @return array<string, mixed>
	 */
	private function withWebResearchTarget(array $call, array $artefact): array {
		$toolId = $call['toolId'];
		$arguments = $call['arguments'];
		if (in_array($toolId, self::WEB_RESEARCH_TOOL_IDS, true) === false) {
			return $artefact;
		}

		$target = $this->resolveWebResearchTarget(toolId: $toolId, arguments: $arguments);
		if ($target === null) {
			return $artefact;
		}

		return array_merge($artefact, ['target' => $target]);
	}//end withWebResearchTarget()

	/**
	 * A computer action's typed text, redacted; a placeholder without a redaction service.
	 *
	 * @param string $text The typed text.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-the-run-records-actions-and-never-stores-screenshots-req-computer-004
	 */
	private function redactText(string $text): string {
		return ($this->redactionService?->redact($text) ?? '«redacted»');
	}//end redactText()

	/**
	 * The trace fragment of a custom tool call: its id, name, version and target, scalars only.
	 *
	 * @param string $toolId The `hermiq.custom_<slug>` id.
	 * @param mixed  $result The tool's decoded result.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/custom-tools/spec.md#requirement-a-custom-tool-passes-the-same-governance-as-every-tool-req-custool-004
	 */
	private function customToolTrace(string $toolId, mixed $result): array {
		$trace = ['id' => $toolId, ...$this->customToolMeta(result: $result)];
		$fragment = ['customTool' => $trace];
		if ($trace['target'] !== '') {
			$fragment['target'] = $trace['target'];
		}

		return $fragment;
	}//end customToolTrace()

	/**
	 * A custom tool result's name, version and target, as strings ('' when missing or not scalar).
	 *
	 * @param mixed $result The tool's decoded result.
	 *
	 * @return array{name: string, version: string, target: string}
	 *
	 * @spec openspec/specs/custom-tools/spec.md#requirement-a-custom-tool-passes-the-same-governance-as-every-tool-req-custool-004
	 */
	private function customToolMeta(mixed $result): array {
		$meta = [];
		if (is_array($result) === true && is_array($result['customTool'] ?? null) === true) {
			$meta = $result['customTool'];
		}

		$fields = ['name' => '', 'version' => '', 'target' => ''];
		foreach (array_keys($fields) as $key) {
			if (is_scalar($meta[$key] ?? null) === true) {
				$fields[$key] = (string)$meta[$key];
			}
		}

		return $fields;
	}//end customToolMeta()

	/**
	 * Lift an `artefact` descriptor out of a tool result for the audit record.
	 *
	 * Returns `['artefact' => ['type' => string, 'id' => string]]` when the result
	 * carries one, `[]` otherwise. Non-scalar members are dropped rather than
	 * stringified, so a tool cannot smuggle a body into the trace by nesting it
	 * under a key this method reads.
	 *
	 * @param mixed $result The facade's decoded tool result.
	 *
	 * @return array<string, mixed> The trace extra fragment.
	 *
	 * @spec openspec/changes/archive/2026-08-15-nc-native-write-tools/specs/nc-native-tools/spec.md#requirement-every-write-is-recorded-with-the-objects-identity-and-without-its-content
	 */
	private function resolveArtefactDescriptor(mixed $result): array {
		$artefact = $this->artefactOf(result: $result);
		$type = ($artefact['type'] ?? null);
		$id = ($artefact['id'] ?? null);
		if (is_scalar($type) === false || is_scalar($id) === false) {
			return [];
		}

		return ['artefact' => ['type' => (string)$type, 'id' => (string)$id]];
	}//end resolveArtefactDescriptor()

	/**
	 * The `artefact` map a tool result names, or none.
	 *
	 * @param mixed $result The tool's result payload.
	 *
	 * @return array<string, mixed> The artefact map, empty when the result names none.
	 */
	private function artefactOf(mixed $result): array {
		if (is_array($result) === false || is_array($result['artefact'] ?? null) === false) {
			return [];
		}

		return $result['artefact'];

	}//end artefactOf()

	/**
	 * Reduce a web-research tool call's arguments to its auditable target:
	 * `webFetch`'s URL reduced to host+path (query string dropped ENTIRELY, never
	 * selectively masked — a search/fetch query string is exactly where a
	 * secret-shaped value could accidentally end up); `webSearch`'s raw query text
	 * (not a URL, so there is no host+path to reduce it to), length-capped.
	 *
	 * @param string $toolId The dotted tool id (`hermiq.webSearch` or
	 *                       `hermiq.webFetch`).
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string|null The target, or null when the relevant argument is absent/empty.
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 */
	private function resolveWebResearchTarget(string $toolId, array $arguments): ?string {
		if ($toolId === 'hermiq.webFetch') {
			return $this->reduceUrlToHostAndPath(url: (string)($arguments['url'] ?? ''));
		}

		$query = trim((string)($arguments['query'] ?? ''));
		if ($query === '') {
			return null;
		}

		if (strlen($query) > self::MAX_SEARCH_QUERY_TARGET_LENGTH) {
			return substr($query, 0, self::MAX_SEARCH_QUERY_TARGET_LENGTH) . '…';
		}

		return $query;
	}//end resolveWebResearchTarget()

	/**
	 * Reduce a URL to `host` + `path` only — the query string is dropped entirely,
	 * never selectively masked (design.md: simpler and safer than
	 * `RedactionService::redactQueryString()`'s per-field masking).
	 *
	 * @param string $url The URL to reduce.
	 *
	 * @return string|null The `host+path`, or null when `$url` has no parseable host.
	 */
	private function reduceUrlToHostAndPath(string $url): ?string {
		$parts = parse_url($url);
		if (is_array($parts) === false || empty($parts['host']) === true) {
			return null;
		}

		return $parts['host'] . (string)($parts['path'] ?? '');
	}//end reduceUrlToHostAndPath()

	/**
	 * Redact a tool call's arguments before they reach the trace/audit record
	 * (ADR-004 redaction-before-persist, extended to the ONE step outcome that
	 * carries arguments at all — see class docblock). JSON-encodes the
	 * argument object, redacts the encoded blob with the same
	 * `RedactionService::redact()` every other free-text audit field already
	 * passes through, then decodes it back so the trace keeps a structured
	 * `arguments` object rather than an opaque string wherever possible.
	 *
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return array<string, mixed> The redacted arguments (or a single opaque
	 *                              placeholder key when redaction could not be
	 *                              round-tripped as JSON — never the raw values).
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-downloadable-redacted-run-trace-mvp
	 */
	public function redactArguments(array $arguments): array {
		if ($this->redactionService === null) {
			// Fail-safe: no redactor wired — never expose raw values.
			return array_fill_keys(array_keys($arguments), '«redacted»');
		}

		$encoded = json_encode($arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (is_string($encoded) === false) {
			return array_fill_keys(array_keys($arguments), '«redacted»');
		}

		$redactedEncoded = $this->redactionService->redact($encoded);
		$decoded = json_decode($redactedEncoded, true);
		if (is_array($decoded) === true) {
			return $decoded;
		}

		// The redaction pass altered the JSON shape (rare) — fall back to a
		// single opaque string rather than losing the redaction outcome.
		return ['_redacted' => $redactedEncoded];
	}//end redactArguments()
}//end class

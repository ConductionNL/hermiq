<?php

/**
 * Hermiq: the extra payload of one tool call's trace step.
 *
 * Carries what a tool call's trace step records beside its timing: the computer
 * action, the artefact the call produced, a custom tool's identity, a code run, an
 * install, or a web-research target. Split out of FacadeToolInvoker, which keeps
 * the governance of the dispatch.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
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
 * The trace step extra of one tool call.
 *
 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
 */
class ToolTraceExtra {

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
	 * @param RedactionService|null $redactionService Redacts free text a trace records; null masks it.
	 *
	 * @return void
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
	 * @param ToolStepRecord $step The call (resolved tool id, decoded arguments), the facade's
	 *                             decoded result — from which an `artefact` descriptor is lifted
	 *                             when the tool produced one (ADR-088; read from the RESULT
	 *                             because a newly created artefact has no id until the write
	 *                             returns) — and the approval the call ran under, if any.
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
	public function extra(ToolStepRecord $step): array {
		$call = $step->call;
		// Tools-browser-and-computer-use D6: machine, action, coordinates, redacted
		// text and approval id; a screenshot only as its hash and size.
		$computer = ComputerActionRecord::traceExtra(
			toolId: $call->toolId,
			arguments: $call->arguments,
			result: $step->result,
			approvalId: $step->approvalId,
			redact: $this->redactText(...)
		);
		if ($computer !== []) {
			return array_merge($this->resolveArtefactDescriptor(result: $step->result), $computer);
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
		return $this->typedTrace(step: $step, artefact: $this->resolveArtefactDescriptor(result: $step->result));
	}//end extra()

	/**
	 * What a custom tool, a code run, an install or a web-research call adds to the artefact.
	 *
	 * @param ToolStepRecord       $step     The call, its result and approval.
	 * @param array<string, mixed> $artefact The artefact descriptor lifted from the result.
	 *
	 * @return array<string, mixed> The trace extra.
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 * @spec openspec/specs/agent-workspace/spec.md#scenario-an-agent-installs-csvkit
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CustomToolDescriptors is used through its static API (a pure
	 * helper or named constructor) with no state to inject.
	 */
	private function typedTrace(ToolStepRecord $step, array $artefact): array {
		$toolId = $step->call->toolId;
		// A custom tool's step names the tool, its version and what it called
		// (tools-custom-tools-without-code REQ-CUSTOOL-004).
		if (CustomToolDescriptors::slugOf(toolId: $toolId) !== null) {
			return array_merge($artefact, self::customToolTrace(toolId: $toolId, result: $step->result));
		}

		// The tools-code-sandbox D6 record: the code, its limits and outcome, outputs capped and redacted.
		if ($toolId === CodeSandboxToolDescriptors::RUN_CODE) {
			return array_merge($artefact, CodeRunTrace::extra(arguments: $step->call->arguments, result: $step->result, redaction: $this->redactionService));
		}

		// An install records the package, its version and the layer's hash
		// (tools-agent-workspace-and-installed-tools D4).
		if ($toolId === CodeSandboxToolDescriptors::INSTALL_TOOL) {
			return array_merge($artefact, ToolInstallTrace::extra(result: $step->result));
		}

		return $this->withWebResearchTarget(toolId: $toolId, arguments: $step->call->arguments, artefact: $artefact);
	}//end typedTrace()

	/**
	 * The trace extra with a web-research tool's target added; unchanged for any other tool,
	 * or when the target cannot be resolved.
	 *
	 * @param string               $toolId    The dotted tool id.
	 * @param array<string, mixed> $arguments The call's arguments.
	 * @param array<string, mixed> $artefact  The trace extra so far.
	 *
	 * @return array<string, mixed>
	 */
	private function withWebResearchTarget(string $toolId, array $arguments, array $artefact): array {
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
	private static function customToolTrace(string $toolId, mixed $result): array {
		$meta = self::customToolMeta(result: $result);
		$trace = ['id' => $toolId, 'name' => '', 'version' => '', 'target' => ''];
		foreach (['name', 'version', 'target'] as $key) {
			if (is_scalar($meta[$key] ?? null) === true) {
				$trace[$key] = (string)$meta[$key];
			}
		}

		$fragment = ['customTool' => $trace];
		if ($trace['target'] !== '') {
			$fragment['target'] = $trace['target'];
		}

		return $fragment;
	}//end customToolTrace()

	/**
	 * The `customTool` block a tool result carries, or an empty list.
	 *
	 * @param mixed $result The tool result.
	 *
	 * @return array
	 */
	private static function customToolMeta(mixed $result): array {
		if (is_array($result) === true && is_array($result['customTool'] ?? null) === true) {
			return $result['customTool'];
		}

		return [];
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
}//end class

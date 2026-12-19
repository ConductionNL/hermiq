<?php

/**
 * Hermiq: the preview a dry run returns in place of a side-effecting tool call.
 *
 * Records the would-have-called trace step with redacted arguments and answers the
 * model with a labelled, simulated result. Split out of FacadeToolInvoker.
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
 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\ToolClassificationService;

/**
 * The simulated result of a tool call a dry run did not make.
 *
 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
 */
class DryRunPreview {

	/**
	 * Constructor.
	 *
	 * @param RunTraceCollector|null $trace            The run trace; null records no step.
	 * @param StreamYieldChannel|null $channel         The stream the preview is also sent on.
	 * @param RedactionService|null  $redactionService Redacts the arguments; null masks them all.
	 * @param ToolClassificationService|null $classifier Tells whether a tool has side effects; null treats every tool as having them.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ?RunTraceCollector $trace = null,
		private readonly ?StreamYieldChannel $channel = null,
		private readonly ?RedactionService $redactionService = null,
		private readonly ?ToolClassificationService $classifier = null,
	) {
	}//end __construct()

	/**
	 * Whether a dry run previews this tool instead of calling it: it has side effects (or cannot be classified).
	 *
	 * @param string                    $toolId     The dotted tool id.
	 * @param array<string, mixed>|null $descriptor The tool's descriptor, when it has one.
	 *
	 * @return bool True when the call is previewed.
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
	 */
	public function previews(string $toolId, ?array $descriptor): bool {
		return $this->classifier === null || $this->classifier->isSideEffecting(id: $toolId, descriptor: $descriptor) === true;
	}//end previews()

	/**
	 * Neutralise a side-effecting tool call during a dry-run: never invoke the
	 * facade, record a `tool` trace step with `outcome='would-have-called'`
	 * carrying REDACTED arguments (the one narrow exception to this class's
	 * "never raw arguments" rule), and return a synthetic, clearly-labelled
	 * result so the LLM's multi-step plan can keep reasoning realistically.
	 *
	 * @param string $toolId The resolved registry tool id.
	 * @param WouldHaveCalled $call The arguments a dry run would have called a tool with.
	 *
	 * @return string JSON-encoded preview envelope for the follow-up LLM turn.
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-downloadable-redacted-run-trace-mvp
	 */
	public function record(string $toolId, WouldHaveCalled $call): string {
		$this->closeStep(call: $call);
		$envelope = $this->previewEnvelope(toolId: $toolId);
		$this->channel?->emitToolResult(payload: ['toolId' => $toolId, 'result' => $envelope, 'isError' => false, 'preview' => true]);

		$encoded = json_encode($envelope);
		if (is_string($encoded) === false) {
			return '{"preview":true}';
		}

		return $encoded;
	}//end record()

	/**
	 * Close the call's trace step as `would-have-called`, with its arguments redacted.
	 *
	 * @param WouldHaveCalled $call The arguments a dry run would have called a tool with.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-downloadable-redacted-run-trace-mvp
	 */
	private function closeStep(WouldHaveCalled $call): void {
		if ($this->trace === null || $call->traceToken === null) {
			return;
		}

		$this->trace->endStep(
			token: $call->traceToken,
			outcome: 'would-have-called',
			extra: ['arguments' => $this->redactArguments(arguments: $call->arguments)]
		);
	}//end closeStep()

	/**
	 * The synthetic, clearly labelled result a dry run answers with.
	 *
	 * @param string $toolId The resolved registry tool id.
	 *
	 * @return array<string, mixed> The preview envelope.
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
	 */
	private function previewEnvelope(string $toolId): array {
		return [
			'preview' => true,
			'toolId' => $toolId,
			'message' => "Dry-run preview: '{$toolId}' was NOT actually invoked — this is a simulated result.",
		];
	}//end previewEnvelope()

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
	private function redactArguments(array $arguments): array {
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

<?php

/**
 * Hermiq CustomToolTarget
 *
 * Checks and normalises the target an admin sends for a custom tool.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\CustomTool
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/custom-tools/spec.md#requirement-an-organisation-admin-can-define-a-custom-tool-without-code-req-custool-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\CustomTool;

use InvalidArgumentException;

/**
 * The target of a custom tool: an OpenRegister flow, or an endpoint of a system connected through integriq.
 *
 * @spec openspec/specs/custom-tools/spec.md#requirement-an-organisation-admin-can-define-a-custom-tool-without-code-req-custool-001
 */
final class CustomToolTarget {

	/**
	 * The target: a flow, or an integriq source with a method and a path.
	 *
	 * @param mixed $raw The target as sent.
	 *
	 * @return array<string, string>
	 *
	 * @throws InvalidArgumentException When it is incomplete.
	 *
	 * @spec openspec/specs/custom-tools/spec.md#requirement-an-organisation-admin-can-define-a-custom-tool-without-code-req-custool-001
	 */
	public function normalise(mixed $raw): array {
		if (is_array($raw) === false) {
			throw new InvalidArgumentException('target: choose a flow or an integriq source');
		}

		$type = (string)($raw['type'] ?? '');
		if ($type === 'flow') {
			return $this->flowTarget(raw: $raw);
		}

		if ($type !== 'integriq') {
			throw new InvalidArgumentException('target.type: must be flow or integriq');
		}

		return $this->integriqTarget(raw: $raw);
	}//end target()

	/**
	 * A flow target: the flow the tool runs.
	 *
	 * @param array<string, mixed> $raw The target as sent.
	 *
	 * @return array<string, string>
	 *
	 * @throws InvalidArgumentException When no flow is chosen.
	 */
	private function flowTarget(array $raw): array {
		$flowId = $this->text(payload: $raw, field: 'flowId');
		if ($flowId === '') {
			throw new InvalidArgumentException('target.flowId: choose the flow the tool runs');
		}

		return ['type' => 'flow', 'flowId' => $flowId];
	}//end flowTarget()

	/**
	 * An integriq target: a source, a method, a path and an optional JSON body template,
	 * and optionally whether it waits for its workflow to post the result back.
	 *
	 * @param array<string, mixed> $raw The target as sent.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws InvalidArgumentException When it is incomplete.
	 *
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-a-webhook-workflow-returns-its-result-to-a-one-time-address-req-handoff-004
	 */
	private function integriqTarget(array $raw): array {
		$source = $this->text(payload: $raw, field: 'source');
		if ($source === '') {
			throw new InvalidArgumentException('target.source: choose the integriq source the tool calls');
		}

		$method = strtoupper($this->text(payload: $raw, field: 'method'));
		if (in_array($method, CustomToolDefinition::METHODS, true) === false) {
			throw new InvalidArgumentException('target.method: must be one of ' . implode(', ', CustomToolDefinition::METHODS));
		}

		$path = $this->text(payload: $raw, field: 'path');
		if (str_starts_with($path, '/') === false || str_contains($path, '://') === true) {
			throw new InvalidArgumentException('target.path: give a path under the source, starting with /');
		}

		$target = ['type' => 'integriq', 'source' => $source, 'method' => $method, 'path' => $path];
		$body   = $this->bodyTemplate(raw: $raw);
		if ($body !== '') {
			$target['bodyTemplate'] = $body;
		}

		return $target + $this->callback(raw: $raw, method: $method);
	}//end integriqTarget()

	/**
	 * Whether the tool waits for its workflow to post the result back, and how long.
	 *
	 * Only a method with a body can hand the workflow its result address. A deadline
	 * that is not a whole number of hours from 1 to 168 is left out, so the handoff's
	 * default of 24 hours applies.
	 *
	 * @param array<string, mixed> $raw    The target as sent.
	 * @param string               $method The checked method.
	 *
	 * @return array<string, mixed> `waitForCallback` and `deadlineHours`, or nothing.
	 *
	 * @throws InvalidArgumentException When a waiting tool uses a method without a body.
	 *
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-a-webhook-workflow-returns-its-result-to-a-one-time-address-req-handoff-004
	 */
	private function callback(array $raw, string $method): array {
		if (($raw['waitForCallback'] ?? false) !== true) {
			return [];
		}

		if (in_array($method, CustomToolDefinition::BODY_METHODS, true) === false) {
			throw new InvalidArgumentException('target.waitForCallback: a workflow that posts its result back is called with POST, PUT or PATCH');
		}

		$range = ['options' => ['min_range' => 1, 'max_range' => CustomToolDefinition::MAX_DEADLINE_HOURS]];
		$hours = filter_var(($raw['deadlineHours'] ?? null), FILTER_VALIDATE_INT, $range);
		if ($hours === false) {
			return ['waitForCallback' => true];
		}

		return ['waitForCallback' => true, 'deadlineHours' => $hours];
	}//end callback()

	/**
	 * The body template of an integriq target, or an empty string when there is none.
	 *
	 * @param array<string, mixed> $raw The target as sent.
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When it is not JSON with {{input.<name>}} placeholders.
	 */
	private function bodyTemplate(array $raw): string {
		$body = $this->text(payload: $raw, field: 'bodyTemplate');
		if ($body !== '' && json_decode(preg_replace('/\{\{\s*input\.[A-Za-z0-9_]+\s*\}\}/', '0', $body) ?? '') === null) {
			throw new InvalidArgumentException('target.bodyTemplate: must be JSON, with {{input.<name>}} where an argument goes');
		}

		return $body;
	}//end bodyTemplate()

	/**
	 * A trimmed text field, or an empty string.
	 *
	 * @param array<string, mixed> $payload The payload.
	 * @param string               $field   The field.
	 *
	 * @return string
	 */
	private function text(array $payload, string $field): string {
		$text = '';
		if (is_string($payload[$field] ?? null) === true) {
			$text = trim($payload[$field]);
		}

		return $text;
	}//end text()
}//end class

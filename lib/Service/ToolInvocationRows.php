<?php

/**
 * Hermiq ToolInvocationRows.
 *
 * The shape, time window and order of the rows the tool-invocation listing
 * returns, shared by its rich and its degraded source.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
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
 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-the-richer-invocation-audit-shape-is-not-yet-available
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Service\ToolOversight\ToolInvocationLog;
use OCA\OpenRegister\Db\AuditTrail;

/**
 * Row helpers for the tool-invocation listing.
 *
 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-the-richer-invocation-audit-shape-is-not-yet-available
 */
final class ToolInvocationRows {

	/**
	 * An outside agent's call as an invocation row: the calling principal is the caller, with the outcome and the refusing gate.
	 *
	 * @param AuditTrail  $log        The `outside-agent-call` audit entry.
	 * @param string|null $occurredAt When it happened (ISO-8601), or null.
	 *
	 * @return array<string, mixed> The row.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#requirement-an-outside-agents-calls-must-be-recorded-like-an-internal-agents
	 */
	public function outsideRow(AuditTrail $log, ?string $occurredAt): array {
		$context = ($log->getChanged() ?? []);

		return [
			'callId' => (string)($log->getUuid() ?? ''),
			'at' => $occurredAt,
			'toolId' => (string)($context['tool'] ?? ''),
			'actingUser' => (string)($context['principal'] ?? ''),
			'paramsDigest' => null,
			'resultSummary' => ['outcome' => (string)($context['outcome'] ?? ''), 'gate' => (string)($context['gate'] ?? ''), 'source' => 'outside-agent'],
			'dataTouched' => [],
		];
	}//end outsideRow()

	/**
	 * The row for an audit entry inside the window that belongs to one of the owners, or null.
	 *
	 * An outside call belongs to the owner whose principal made it; an internal call to the owner who acted.
	 *
	 * @param AuditTrail                          $log      The audit entry.
	 * @param array<string, int|string>           $ownerSet The owner uids as keys.
	 * @param array{from: ?string, to: ?string}   $window   Optional ISO 8601 bounds (inclusive).
	 *
	 * @return array<string, mixed>|null The row, or null when it is outside the window or not the owners'.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#requirement-an-outside-agents-calls-must-be-recorded-like-an-internal-agents
	 */
	public function ownedRow(AuditTrail $log, array $ownerSet, array $window): ?array {
		$occurredAt = $this->occurredAt(log: $log);
		if ($this->inWindow(occurredAt: $occurredAt, window: $window) === false) {
			return null;
		}

		if ($log->getAction() === ToolInvocationLog::OUTSIDE_ACTION) {
			return $this->ownedOutsideRow(log: $log, ownerSet: $ownerSet, occurredAt: $occurredAt);
		}

		if (isset($ownerSet[(string)($log->getUser() ?? '')]) === false) {
			return null;
		}

		return $this->richRow(log: $log, occurredAt: $occurredAt);
	}//end ownedRow()

	/**
	 * An outside call's row when its principal is an owner: another user's calls and refusals are not theirs to read.
	 *
	 * @param AuditTrail                $log        The `outside-agent-call` entry.
	 * @param array<string, int|string> $ownerSet   The owner uids as keys.
	 * @param string|null               $occurredAt When it happened (ISO-8601), or null.
	 *
	 * @return array<string, mixed>|null The row, or null.
	 */
	private function ownedOutsideRow(AuditTrail $log, array $ownerSet, ?string $occurredAt): ?array {
		if (isset($ownerSet[(string)(($log->getChanged() ?? [])['principal'] ?? '')]) === false) {
			return null;
		}

		return $this->outsideRow(log: $log, occurredAt: $occurredAt);
	}//end ownedOutsideRow()

	/**
	 * One rich row.
	 *
	 * The audit entry never carries raw argument values (REQ-DERIVED-006: "never raw
	 * object payloads") — only a SHA-256 digest survives. Surfacing the digest is
	 * honest; inventing decoded field values is not.
	 *
	 * @param AuditTrail $log The MCP audit entry.
	 * @param string|null $occurredAt Its timestamp.
	 *
	 * @return array<string, mixed> The row.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-the-richer-invocation-audit-shape-is-not-yet-available
	 */
	public function richRow(AuditTrail $log, ?string $occurredAt): array {
		return [
			'callId' => (string)($log->getUuid() ?? ''),
			'at' => $occurredAt,
			'toolId' => $log->getToolId(),
			'actingUser' => (string)($log->getUser() ?? ''),
			'paramsDigest' => $log->getParamsDigest(),
			'resultSummary' => $log->getResultSummary(),
			'dataTouched' => array_values(array_filter([$log->getObjectUuid()])),
		];
	}//end richRow()

	/**
	 * An entry's timestamp as ISO 8601, or null when it has none.
	 *
	 * @param AuditTrail $log The audit entry.
	 *
	 * @return string|null The timestamp.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-the-richer-invocation-audit-shape-is-not-yet-available
	 */
	public function occurredAt(AuditTrail $log): ?string {
		return $log->getCreated()?->format('c');
	}//end occurredAt()

	/**
	 * Rows ordered newest first (ISO 8601 strings sort lexically).
	 *
	 * @param array<int, array<string, mixed>> $rows The rows.
	 *
	 * @return array<int, array<string, mixed>> The rows, newest first.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-the-richer-invocation-audit-shape-is-not-yet-available
	 */
	public function newestFirst(array $rows): array {
		usort($rows, static fn (array $a, array $b): int => strcmp((string)$b['at'], (string)$a['at']));
		return $rows;
	}//end newestFirst()

	/**
	 * The `[from, to]` window from the request parameters; an empty parameter leaves that side open.
	 *
	 * @param string $from The lower bound parameter.
	 * @param string $to The upper bound parameter.
	 *
	 * @return array{from: ?string, to: ?string} The window.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-the-richer-invocation-audit-shape-is-not-yet-available
	 */
	public function window(string $from, string $to): array {
		return ['from' => $this->bound(value: $from), 'to' => $this->bound(value: $to)];
	}//end window()

	/**
	 * Whether a row's timestamp falls within an optional `[from, to]` window
	 * (string comparison — both are ISO 8601, sortable lexically). A row without
	 * a timestamp is only in an open window.
	 *
	 * @param string|null $occurredAt The row's timestamp, or null.
	 * @param array{from: ?string, to: ?string} $window Optional bounds (inclusive).
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-the-richer-invocation-audit-shape-is-not-yet-available
	 */
	public function inWindow(?string $occurredAt, array $window): bool {
		if ($occurredAt === null) {
			return ($window['from'] === null && $window['to'] === null);
		}

		return ($occurredAt >= ($window['from'] ?? '') && $occurredAt <= ($window['to'] ?? $occurredAt));
	}//end inWindow()

	/**
	 * A window bound from a request parameter: null when it is empty.
	 *
	 * @param string $value The parameter.
	 *
	 * @return string|null The bound.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-the-richer-invocation-audit-shape-is-not-yet-available
	 */
	private function bound(string $value): ?string {
		if ($value === '') {
			return null;
		}

		return $value;
	}//end bound()
}//end class

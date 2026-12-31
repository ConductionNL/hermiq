<?php

/**
 * Hermiq BudgetPayloadRules.
 *
 * Pure rules of a budget: the cross-field validation a JSON-Schema `oneOf` cannot express,
 * the period window, and the coercion of request-supplied limits. Split out of
 * `BudgetService`, which keeps the persistence and the dispatch-path reads.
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
 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\OpenRegister\Db\AuditTrail;

/**
 * Stateless budget rules.
 *
 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
 */
final class BudgetPayloadRules
{
	/**
	 * Validate the cross-field constraints a JSON-Schema `oneOf` cannot express on
	 * this project's OpenRegister tooling (design.md's documented gap).
	 *
	 * @param array<string, mixed> $payload The candidate budget payload.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When scope/agentId/period/limits are invalid.
	 *
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
	 */
	public function validate(array $payload): void {
		$this->validateScope(payload: $payload);
		$this->validatePeriod(payload: $payload);
		$this->validateLimits(payload: $payload);

	}//end validate()

	/**
	 * Refuse a scope other than `organisation` or `agent`, and an agent scope without
	 * an agentId.
	 *
	 * @param array<string, mixed> $payload The budget payload.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the scope is invalid.
	 *
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
	 */
	public function validateScope(array $payload): void {
		$scope = (string)($payload['scope'] ?? '');
		if (in_array($scope, ['organisation', 'agent'], true) === false) {
			throw new InvalidArgumentException('scope must be "organisation" or "agent"');
		}

		if ($scope === 'agent' && trim((string)($payload['agentId'] ?? '')) === '') {
			throw new InvalidArgumentException('agentId is required when scope=agent');
		}

	}//end validateScope()

	/**
	 * Refuse a period other than daily, weekly or monthly.
	 *
	 * @param array<string, mixed> $payload The budget payload.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the period is invalid.
	 *
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
	 */
	public function validatePeriod(array $payload): void {
		$period = (string)($payload['period'] ?? '');
		if (in_array($period, ['daily', 'weekly', 'monthly'], true) === false) {
			throw new InvalidArgumentException('period must be "daily", "weekly" or "monthly"');
		}

	}//end validatePeriod()

	/**
	 * Refuse a payload that sets neither a token nor a EUR limit.
	 *
	 * @param array<string, mixed> $payload The budget payload.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When no limit is set.
	 *
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
	 */
	public function validateLimits(array $payload): void {
		$hasToken = $this->isLimitSet(limit: ($payload['tokenLimit'] ?? null));
		$hasEur = $this->isLimitSet(limit: ($payload['eurLimit'] ?? null));
		if ($hasToken === false && $hasEur === false) {
			throw new InvalidArgumentException('At least one of tokenLimit or eurLimit is required');
		}

	}//end validateLimits()

	/**
	 * Whether a limit value is set: anything but null or the empty string (zero counts).
	 *
	 * @param mixed $limit The limit value.
	 *
	 * @return bool True when set.
	 *
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
	 */
	public function isLimitSet(mixed $limit): bool {
		return ($limit !== null && $limit !== '');

	}//end isLimitSet()

	/**
	 * Compute the [start, end) UTC window and period key for a period kind, anchored
	 * to `$now`.
	 *
	 * @param string $period `daily`|`weekly`|`monthly`.
	 * @param DateTimeImmutable $now The current UTC moment.
	 *
	 * @return array{start: DateTimeImmutable, end: DateTimeImmutable, key: string}
	 *
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
	 */
	public function periodWindow(string $period, DateTimeImmutable $now): array {
		if ($period === 'daily') {
			$start = $now->setTime(0, 0, 0);
			return [
				'start' => $start,
				'end' => $start->modify('+1 day'),
				'key' => $start->format('Y-m-d'),
			];
		}

		if ($period === 'weekly') {
			$start = $now->setTime(0, 0, 0)->modify('monday this week');
			return [
				'start' => $start,
				'end' => $start->modify('+7 days'),
				'key' => $now->format('o-\WW'),
			];
		}

		// Default: monthly.
		$start = $now->setTime(0, 0, 0)->modify('first day of this month');
		return [
			'start' => $start,
			'end' => $start->modify('+1 month'),
			'key' => $now->format('Y-m'),
		];

	}//end periodWindow()

	/**
	 * Coerce a request-supplied value to an int, or null when empty/absent.
	 *
	 * @param mixed $value The candidate value.
	 *
	 * @return int|null
	 *
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
	 */
	public function intOrNull(mixed $value): ?int {
		if ($value === null || $value === '') {
			return null;
		}

		return (int)$value;
	}//end intOrNull()

	/**
	 * Coerce a request-supplied value to a float, or null when empty/absent.
	 *
	 * @param mixed $value The candidate value.
	 *
	 * @return float|null
	 *
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
	 */
	public function floatOrNull(mixed $value): ?float {
		if ($value === null || $value === '') {
			return null;
		}

		return (float)$value;
	}//end floatOrNull()
	/**
	 * Whether a run entry was created inside a period window (start inclusive, end exclusive).
	 *
	 * @param AuditTrail $log The run entry.
	 * @param array{start: DateTimeImmutable, end: DateTimeImmutable, key: string} $window The period window.
	 *
	 * @return bool True when inside the window.
	 *
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
	 */
	public function isInWindow(AuditTrail $log, array $window): bool {
		$created = $log->getCreated();
		return $created !== null && $created >= $window['start'] && $created < $window['end'];

	}//end isInWindow()
	/**
	 * The prompt plus completion tokens a run entry recorded; none without a usage record.
	 *
	 * @param AuditTrail $log The run entry.
	 *
	 * @return int The tokens.
	 *
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
	 */
	public function runTokens(AuditTrail $log): int {
		$usage = (($log->getChanged() ?? [])['usage'] ?? null);
		if (is_array($usage) === false) {
			return 0;
		}

		return (int)($usage['promptTokens'] ?? 0) + (int)($usage['completionTokens'] ?? 0);

	}//end runTokens()
}//end class

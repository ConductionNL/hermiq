<?php

/**
 * Hermiq RunTotalsCounter.
 *
 * Adds one counted run entry to the status, latency and token totals the analytics
 * response is built from.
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
 * @spec openspec/changes/archive/2026-09-06-run-analytics/tasks.md#1-analyticsservice
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

/**
 * Counts one run entry into the running analytics totals.
 */
class RunTotalsCounter
{

    /**
     * The status an agent run ends in when it succeeded.
     *
     * @var string
     */
    private const STATUS_OK = 'ok';

    /**
     * Add one counted run to the status, latency and token totals.
     *
     * @param array<string, mixed> $totals  The running totals, updated in place.
     * @param array<string, mixed> $context The run entry's context.
     *
     * @return bool Whether the run succeeded.
     *
     * @spec openspec/changes/archive/2026-09-06-run-analytics/tasks.md#task-1-3
     */
    public function count(array &$totals, array $context): bool
    {
        $status = (string) ($context['status'] ?? 'unknown');

        $totals['totalRuns']++;
        $succeeded = ($status === self::STATUS_OK);
        $totals['successRuns'] += (int) $succeeded;

        $totals['statusBreakdown'][$status] = (($totals['statusBreakdown'][$status] ?? 0) + 1);

        if (isset($context['durationMs']) === true && is_numeric($context['durationMs']) === true) {
            $totals['durations'][] = (int) $context['durationMs'];
        }

        // Accumulate LLM token usage when OpenRegister recorded it (run-cost).
        $usage = ($context['usage'] ?? null);
        if (is_array($usage) === true && (isset($usage['promptTokens']) === true || isset($usage['completionTokens']) === true)) {
            $totals['promptTokens']     += (int) ($usage['promptTokens'] ?? 0);
            $totals['completionTokens'] += (int) ($usage['completionTokens'] ?? 0);
            $totals['tokensRecorded']    = true;
        }

        return $succeeded;

    }//end count()

}//end class

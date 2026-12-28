<?php

/**
 * Hermiq RunStatistics.
 *
 * The three small calculations behind the run-analytics payload: a percentage rate, the
 * token-usage block and the latency summary. Split out of AnalyticsService so that class
 * stays within the class-complexity threshold; the figures are unchanged.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/run-analytics/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

/**
 * Rate, token and latency figures of the run-analytics payload.
 *
 * @spec openspec/specs/run-analytics/spec.md
 */
final class RunStatistics
{

    /**
     * A percentage rate rounded to one decimal (0 when the denominator is 0).
     *
     * @param int $numerator   The numerator.
     * @param int $denominator The denominator.
     *
     * @return float The rate as a percentage.
     *
     * @spec openspec/specs/run-analytics/spec.md
     */
    public function rate(int $numerator, int $denominator): float
    {
        if ($denominator === 0) {
            return 0.0;
        }

        return round((((float) ($numerator / $denominator)) * 100.0), 1);

    }//end rate()

    /**
     * LLM token usage from OpenRegister's ChatService (run-cost recording).
     *
     * When no run recorded usage yet, availability is false rather than a
     * fabricated zero — and `total` is NULL, not 0. A consumer that renders the
     * total without also reading `available` — which is exactly what a
     * declarative KPI tile does — would otherwise print a confident "0 tokens"
     * for "nobody recorded any usage". Null renders as an em-dash, which is the
     * truth. `prompt` / `completion` stay numeric: they are only ever read
     * behind an `available` check.
     *
     * @param boolean $recorded   Whether any run reported usage.
     * @param integer $prompt     Prompt tokens summed across the runs.
     * @param integer $completion Completion tokens summed across the runs.
     *
     * @return array<string, mixed> The tokens block.
     *
     * @spec openspec/changes/archive/2026-09-06-run-analytics/tasks.md#task-1-3
     */
    public function tokens(bool $recorded, int $prompt, int $completion): array
    {
        $total = null;
        if ($recorded === true) {
            $total = ($prompt + $completion);
        }

        return [
            'available'  => $recorded,
            'prompt'     => $prompt,
            'completion' => $completion,
            'total'      => $total,
        ];

    }//end tokens()

    /**
     * Latency summary (avg/min/max ms, plus the average in seconds) over the
     * collected durations.
     *
     * `avgSeconds` exists because the Dashboard's latency KPI is a declarative
     * `type:"stat"` tile: a tile formats and suffixes ONE number, it cannot
     * switch units at a threshold the way the hand-written widget did (ms below
     * a second, seconds above). Agent runs are seconds-scale work, so seconds
     * is the honest single unit — and `avgMs` stays for callers that want the
     * raw figure.
     *
     * @param array<int, int> $durations The per-run durations in ms.
     *
     * @return array<string, int|float|null> The latency summary.
     *
     * @spec openspec/specs/run-analytics/spec.md
     */
    public function latency(array $durations): array
    {
        if ($durations === []) {
            return [
                'avgMs'      => null,
                'avgSeconds' => null,
                'minMs'      => null,
                'maxMs'      => null,
            ];
        }

        $avgMs = (int) round(array_sum($durations) / count($durations));

        return [
            'avgMs'      => $avgMs,
            'avgSeconds' => round(($avgMs / 1000), 1),
            'minMs'      => min($durations),
            'maxMs'      => max($durations),
        ];

    }//end latency()
}//end class

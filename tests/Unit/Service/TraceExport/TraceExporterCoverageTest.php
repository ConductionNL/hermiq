<?php

/**
 * TraceExporter: a filter that answers with a structure, numeric and unparseable timestamps.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-25-observability-export-traces/tasks.md#task-2-the-exporter
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\TraceExport;

use OCA\Hermiq\Kernel\Contracts\GuardrailPolicyServiceInterface;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\TraceExport\TraceExporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\TraceExport\TraceExporter::class)]
final class TraceExporterCoverageTest extends TestCase {

	/**
	 * An exporter whose output filter answers with this value and whose redaction changes nothing.
	 *
	 * @param mixed $filtered What the filter returns.
	 *
	 * @return TraceExporter
	 */
	private function exporter(mixed $filtered): TraceExporter {
		$guardrails = $this->createMock(GuardrailPolicyServiceInterface::class);
		$guardrails->method('effectivePolicyFor')->willReturn([]);
		$guardrails->method('filterOutputValue')->willReturn($filtered);
		$redaction = $this->createMock(RedactionService::class);
		$redaction->method('redact')->willReturnArgument(0);

		return new TraceExporter(guardrails: $guardrails, redaction: $redaction);
	}

	public function testAFilterAnsweringWithAStructureIsExportedAsJson(): void {
		$trace = $this->exporter(filtered: ['masked' => 'a/b'])->fromRun(
			context: ['startedAt' => 100, 'endedAt' => 101, 'prompt' => 'p', 'summary' => 's'],
			trigger: 'schedule',
			content: 'redacted-text'
		);

		self::assertSame('{"masked":"a/b"}', $trace['root']['attributes']['hermiq.input']);
	}

	public function testUnixSecondsAreTakenAndAnUnparseableTimeFallsBackToTheRunStart(): void {
		$trace = $this->exporter(filtered: '')->fromRun(
			context: ['startedAt' => '100.5', 'endedAt' => 102, 'steps' => [['type' => 'tool', 'name' => 't', 'startedAt' => 'not a time']]],
			trigger: 'schedule',
			content: 'metadata'
		);

		self::assertSame(100500000000, $trace['root']['start']);
		self::assertSame(102000000000, $trace['root']['end']);
		self::assertSame(100500000000, $trace['children'][0]['start']);
	}
}

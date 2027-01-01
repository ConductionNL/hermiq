<?php

/**
 * EvidenceReports hands the report-backed evidence on, and says "unevidenced"
 * when a report is not wired.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-the-ai-act-article-4-control-reads-its-status-from-completions-req-ailit-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Compliance;

use OCA\Hermiq\Kernel\Contracts\LiteracyReportInterface;
use OCA\Hermiq\Service\Compliance\EvidenceReports;
use OCA\Hermiq\Service\Eval\BiasCheckEvidence;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EvidenceReports::class)]
class EvidenceReportsTest extends TestCase {

	public function testLiteracyDelegatesToTheReportWithTheOrganisation(): void {
		$report = $this->createMock(LiteracyReportInterface::class);
		$report->expects($this->once())
			->method('evidence')
			->with('org-1')
			->willReturn(['status' => 'satisfied', 'detail' => '3 of 3 complete']);

		$reports = new EvidenceReports(literacyReport: $report);

		$this->assertSame(['status' => 'satisfied', 'detail' => '3 of 3 complete'], $reports->literacy('org-1'));
	}

	public function testLiteracyIsUnevidencedWithoutAReport(): void {
		$result = (new EvidenceReports())->literacy('org-1');

		$this->assertSame('unevidenced', $result['status']);
		$this->assertSame('The AI literacy report is not available.', $result['detail']);
	}

	public function testBiasTestingDelegatesToTheEvidence(): void {
		$evidence = $this->createMock(BiasCheckEvidence::class);
		$evidence->expects($this->once())
			->method('evidence')
			->willReturn(['status' => 'partial', 'detail' => '1 of 2 agents checked']);

		$reports = new EvidenceReports(biasCheckEvidence: $evidence);

		$this->assertSame(['status' => 'partial', 'detail' => '1 of 2 agents checked'], $reports->biasTesting());
	}

	public function testBiasTestingIsUnevidencedWithoutEvidence(): void {
		$result = (new EvidenceReports())->biasTesting();

		$this->assertSame('unevidenced', $result['status']);
		$this->assertSame('The bias check evidence is not available.', $result['detail']);
	}

	public function testLatestBiasCheckDelegatesWithTheAgentId(): void {
		$check    = ['runId' => 'r1', 'datasetId' => 'd1', 'passRate' => 0.9, 'date' => '2026-12-01', 'startedAt' => '2026-12-01T10:00:00Z'];
		$evidence = $this->createMock(BiasCheckEvidence::class);
		$evidence->expects($this->once())
			->method('latestFor')
			->with('agent-7')
			->willReturn($check);

		$reports = new EvidenceReports(biasCheckEvidence: $evidence);

		$this->assertSame($check, $reports->latestBiasCheck('agent-7'));
	}

	public function testLatestBiasCheckIsNullWithoutEvidence(): void {
		$this->assertNull((new EvidenceReports())->latestBiasCheck('agent-7'));
	}
}

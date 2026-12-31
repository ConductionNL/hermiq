<?php

/**
 * The per-run audit write of a scheduled run (run-audit-log).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Schedule
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use DateTimeImmutable;
use OCA\Hermiq\Service\AgentBuildService;
use OCA\Hermiq\Service\AgentVersionService;
use OCA\Hermiq\Service\AiFeature\RunRetentionPolicy;
use OCA\Hermiq\Service\Schedule\RunAuditWriter;
use OCA\Hermiq\Service\SkillVersionService;
use OCA\Hermiq\Service\TraceExport\TraceExportQueue;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(RunAuditWriter::class)]
final class RunAuditWriterTest extends TestCase {

	private AuditTrailMapper&MockObject $auditTrail;

	private AgentVersionService&MockObject $agentVersions;

	private SkillVersionService&MockObject $skillVersions;

	/** @var array<int, ObjectAuditEvent> */
	private array $events = [];

	protected function setUp(): void {
		$this->events = [];
		$this->auditTrail = $this->createMock(AuditTrailMapper::class);
		$this->auditTrail->method('recordObjectEvent')->willReturnCallback(
			function (ObjectAuditEvent $event): AuditTrail {
				$this->events[] = $event;
				return new AuditTrail();
			}
		);
		$this->agentVersions = $this->createMock(AgentVersionService::class);
		$this->skillVersions = $this->createMock(SkillVersionService::class);
	}//end setUp()

	/**
	 * A schedule entity.
	 *
	 * @return ObjectEntity
	 */
	private function schedule(): ObjectEntity {
		$schedule = new ObjectEntity();
		$schedule->setUuid('schedule-1');
		return $schedule;
	}//end schedule()

	public function testTheVersionPinsAreResolvedAsTheyStoodWhenTheRunStarted(): void {
		$startedAt = new DateTimeImmutable('2026-12-20T03:00:00Z');
		$this->skillVersions->expects($this->once())->method('pinsFor')
			->with(['skill-a'], $startedAt)->willReturn(['skill-a' => 'v-skill-a']);
		$this->agentVersions->expects($this->once())->method('versionIdAt')
			->with('agent-1', $startedAt)->willReturn('v-agent-1');
		$builds = $this->createMock(AgentBuildService::class);
		$builds->method('pinnedBuildIdOf')->with('agent-1')->willReturn('build-7');

		$writer = new RunAuditWriter(
			auditTrailMapper: $this->auditTrail,
			agentVersionService: $this->agentVersions,
			skillVersionService: $this->skillVersions,
			agentBuilds: $builds,
		);

		self::assertSame(
			['skillVersions' => ['skill-a' => 'v-skill-a'], 'agentVersion' => 'v-agent-1', 'buildId' => 'build-7'],
			$writer->versionPins(agentId: 'agent-1', skillUuids: ['skill-a'], startedAt: $startedAt)
		);
	}//end testTheVersionPinsAreResolvedAsTheyStoodWhenTheRunStarted()

	public function testWithoutABuildServiceTheRunRecordsNoBuild(): void {
		$writer = new RunAuditWriter(
			auditTrailMapper: $this->auditTrail,
			agentVersionService: $this->agentVersions,
			skillVersionService: $this->skillVersions,
		);

		self::assertNull($writer->versionPins(agentId: 'agent-1', skillUuids: [], startedAt: new DateTimeImmutable())['buildId']);
	}//end testWithoutABuildServiceTheRunRecordsNoBuild()

	public function testPersistStampsTheRetentionWritesTheRunEntryAndHandsItToTraceExport(): void {
		$retention = $this->createMock(RunRetentionPolicy::class);
		$retention->expects($this->once())->method('stamp')
			->with(['status' => 'success', 'organisation' => 'org-1'], 'summaries')
			->willReturn(['status' => 'success', 'organisation' => 'org-1', 'retentionDays' => 30]);
		$traces = $this->createMock(TraceExportQueue::class);
		$traces->expects($this->once())->method('enqueueRun')
			->with(['status' => 'success', 'organisation' => 'org-1', 'retentionDays' => 30], 'schedule', 'org-1');

		$writer = new RunAuditWriter(
			auditTrailMapper: $this->auditTrail,
			agentVersionService: $this->agentVersions,
			skillVersionService: $this->skillVersions,
			retentionPolicy: $retention,
			traceExportQueue: $traces,
		);
		$schedule = $this->schedule();
		$writer->persist(schedule: $schedule, context: ['status' => 'success', 'organisation' => 'org-1'], featureSlug: static fn (): string => 'summaries');

		self::assertCount(1, $this->events);
		self::assertSame($schedule, $this->events[0]->object);
		self::assertSame('run', $this->events[0]->action);
		self::assertSame(['status' => 'success', 'organisation' => 'org-1', 'retentionDays' => 30], $this->events[0]->context);
	}//end testPersistStampsTheRetentionWritesTheRunEntryAndHandsItToTraceExport()

	public function testWithoutARetentionPolicyTheFeatureIsNeverLookedUp(): void {
		$writer = new RunAuditWriter(
			auditTrailMapper: $this->auditTrail,
			agentVersionService: $this->agentVersions,
			skillVersionService: $this->skillVersions,
		);
		$writer->persist(
			schedule: $this->schedule(),
			context: ['status' => 'error'],
			featureSlug: static function (): string {
				self::fail('The feature lookup must not run without a retention policy.');
			}
		);

		self::assertCount(1, $this->events);
		self::assertSame(['status' => 'error'], $this->events[0]->context);
	}//end testWithoutARetentionPolicyTheFeatureIsNeverLookedUp()

	public function testRecordWritesTheContextUnchanged(): void {
		$writer = new RunAuditWriter(
			auditTrailMapper: $this->auditTrail,
			agentVersionService: $this->agentVersions,
			skillVersionService: $this->skillVersions,
		);
		$writer->record(schedule: $this->schedule(), context: ['status' => 'paused_offboarding', 'offboardedUser' => 'alice']);

		self::assertCount(1, $this->events);
		self::assertSame('run', $this->events[0]->action);
		self::assertSame(['status' => 'paused_offboarding', 'offboardedUser' => 'alice'], $this->events[0]->context);
	}//end testRecordWritesTheContextUnchanged()
}//end class

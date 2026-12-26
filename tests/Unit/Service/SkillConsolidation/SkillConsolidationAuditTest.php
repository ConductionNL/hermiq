<?php

/**
 * The AuditTrail writes of skill consolidation (skill-self-improvement).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\SkillConsolidation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-consolidation-and-its-evals-respect-the-kill-switch-and-budget-hard-caps
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\SkillConsolidation;

use OCA\Hermiq\Service\SkillConsolidation\SkillConsolidationAudit;
use OCA\Hermiq\Service\SkillConsolidationService;
use OCA\Hermiq\Service\TraceExport\TraceExportQueue;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

#[CoversClass(SkillConsolidationAudit::class)]
final class SkillConsolidationAuditTest extends TestCase {

	private AuditTrailMapper&MockObject $auditTrail;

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
	}//end setUp()

	/**
	 * An object entity with a uuid.
	 *
	 * @param string $uuid The uuid.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		return $entity;
	}//end entity()

	public function testTheConsolidationUsageIsARunEntryEstimatedFromPromptAndResponseAndGoesToTraceExport(): void {
		$expected = [
			'status' => 'consolidation',
			'usage' => ['promptTokens' => 3, 'completionTokens' => 2],
			'summary' => 'Skill consolidation LLM pass (skill-self-improvement).',
		];
		$traces = $this->createMock(TraceExportQueue::class);
		$traces->expects($this->once())->method('enqueueRun')->with($expected, 'skill');

		$audit = new SkillConsolidationAudit(auditTrailMapper: $this->auditTrail, logger: new NullLogger(), traceExportQueue: $traces);
		$audit->consolidationUsage(draft: $this->entity(uuid: 'd1'), prompt: str_repeat('p', 9), response: str_repeat('r', 8));

		self::assertCount(1, $this->events);
		self::assertSame('run', $this->events[0]->action);
		self::assertSame($expected, $this->events[0]->context);
	}//end testTheConsolidationUsageIsARunEntryEstimatedFromPromptAndResponseAndGoesToTraceExport()

	public function testABlockedAttemptIsATimestampedSkillDraftEntryOnTheSkill(): void {
		$audit = new SkillConsolidationAudit(auditTrailMapper: $this->auditTrail, logger: new NullLogger());
		$skill = $this->entity(uuid: 'sk1');
		$audit->blockedAttempt(skill: $skill, context: ['transition' => 'blocked', 'reason' => 'budget']);

		self::assertCount(1, $this->events);
		self::assertSame($skill, $this->events[0]->object);
		self::assertSame(SkillConsolidationService::AUDIT_ACTION, $this->events[0]->action);
		self::assertSame('blocked', $this->events[0]->context['transition']);
		self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', (string)$this->events[0]->context['at']);
	}//end testABlockedAttemptIsATimestampedSkillDraftEntryOnTheSkill()

	public function testAFailedWriteIsLoggedNotThrown(): void {
		$failing = $this->createMock(AuditTrailMapper::class);
		$failing->method('recordObjectEvent')->willThrowException(new RuntimeException('audit down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('Hermiq could not write blocked-consolidation audit for skill sk1: audit down');

		(new SkillConsolidationAudit(auditTrailMapper: $failing, logger: $logger))
			->blockedAttempt(skill: $this->entity(uuid: 'sk1'), context: []);
	}//end testAFailedWriteIsLoggedNotThrown()
}//end class

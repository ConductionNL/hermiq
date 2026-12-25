<?php

/**
 * Hermiq EvalRunAudit unit tests (an eval run writes one redacted run audit entry).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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
 * @spec openspec/specs/agent-evals/spec.md
 * @spec openspec/specs/run-audit-log/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\Hermiq\Service\EvalRunAudit;
use OCA\Hermiq\Service\RecordedEvalRun;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\SkillVersionService;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Unit tests for EvalRunAudit.
 */
class EvalRunAuditTest extends TestCase {

	/**
	 * A completed recorded run.
	 *
	 * @param DateTimeImmutable $startedAt The run start.
	 *
	 * @return RecordedEvalRun
	 */
	private function recorded(DateTimeImmutable $startedAt): RecordedEvalRun {
		$entity = new ObjectEntity();
		$entity->setUuid('run-1');
		$recorded             = new RecordedEvalRun(evalRun: $entity, startedAt: $startedAt);
		$recorded->status     = 'completed';
		$recorded->passRate   = 0.75;
		$recorded->usage      = ['totalTokens' => 120];
		$recorded->skillsUsed = ['skill-1'];
		return $recorded;
	}//end recorded()

	/**
	 * The entry carries the run id, timing, usage, skill pins at run start and a redacted summary.
	 *
	 * @return void
	 */
	public function testWritesOneRedactedRunEntry(): void {
		$startedAt = new DateTimeImmutable('2026-12-20T01:00:00+00:00');
		$events    = [];
		$mapper    = $this->createMock(AuditTrailMapper::class);
		$mapper->method('recordObjectEvent')->willReturnCallback(
			static function (ObjectAuditEvent $event) use (&$events) {
				$events[] = $event;
				return null;
			}
		);
		$versions = $this->createMock(SkillVersionService::class);
		$versions->method('pinsFor')->willReturnCallback(
			static fn (array $skillUuids, ?DateTimeInterface $at=null): array => ['skill-1' => 'v@' . $at?->format('c')]
		);
		$redaction = $this->createMock(RedactionService::class);
		$redaction->method('redact')->willReturnCallback(static fn (string $text): string => '[r]' . $text);

		(new EvalRunAudit(
			auditTrailMapper: $mapper,
			logger: $this->createMock(LoggerInterface::class),
			redactionService: $redaction,
			skillVersionService: $versions
		))->writeRunAudit($this->recorded($startedAt));

		self::assertCount(1, $events);
		self::assertSame('run', $events[0]->action);
		$context = $events[0]->context;
		self::assertSame('completed', $context['status']);
		self::assertSame('run-1', $context['runId']);
		self::assertSame('2026-12-20T01:00:00+00:00', $context['startedAt']);
		self::assertGreaterThan(0, $context['durationMs']);
		self::assertSame(['totalTokens' => 120], $context['usage']);
		self::assertSame(['skill-1'], $context['skillsUsed']);
		self::assertSame(['skill-1' => 'v@2026-12-20T01:00:00+00:00'], $context['skillVersions']);
		self::assertSame('[r]Eval run completed — pass rate 0.75', $context['summary']);
	}//end testWritesOneRedactedRunEntry()

	/**
	 * A failing audit write is logged and never fails the run.
	 *
	 * @return void
	 */
	public function testAuditFailureIsLogged(): void {
		$mapper = $this->createMock(AuditTrailMapper::class);
		$mapper->method('recordObjectEvent')->willThrowException(new RuntimeException('db gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(self::stringContains('run-1: db gone'));

		(new EvalRunAudit(
			auditTrailMapper: $mapper,
			logger: $logger,
			redactionService: $this->createMock(RedactionService::class),
			skillVersionService: $this->createMock(SkillVersionService::class)
		))->writeRunAudit($this->recorded(new DateTimeImmutable()));
	}//end testAuditFailureIsLogged()
}//end class

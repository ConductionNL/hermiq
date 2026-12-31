<?php

/**
 * Unit tests for SkillConsolidationTask.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\BackgroundJob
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
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-consolidation-proposes-a-draft-version-and-never-edits-the-active-skill
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\BackgroundJob;

use OCA\Hermiq\BackgroundJob\SkillConsolidationTask;
use OCA\Hermiq\Kernel\Contracts\SkillConsolidationServiceInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * The daily job runs one consolidation pass and never lets a failure escape.
 */
#[CoversClass(SkillConsolidationTask::class)]
class SkillConsolidationTaskTest extends TestCase {

	private function job(ContainerInterface $container, LoggerInterface $logger): SkillConsolidationTask {
		return new SkillConsolidationTask($this->createStub(ITimeFactory::class), $container, $logger);
	}

	private function runJob(SkillConsolidationTask $job): void {
		(new ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	public function testTheJobRunsOncePerDay(): void {
		$job = $this->job($this->createStub(ContainerInterface::class), $this->createStub(LoggerInterface::class));

		$this->assertSame(86400, $job->getInterval());
	}

	public function testARunStartsOneConsolidationPass(): void {
		$service = $this->createMock(SkillConsolidationServiceInterface::class);
		$service->expects($this->once())->method('runPass')->willReturn([]);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->once())->method('get')->with(SkillConsolidationServiceInterface::class)->willReturn($service);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		$this->runJob($this->job($container, $logger));
	}

	public function testAFailedPassIsLoggedAsAWarningNotThrown(): void {
		$service = $this->createStub(SkillConsolidationServiceInterface::class);
		$service->method('runPass')->willThrowException(new RuntimeException('model down'));
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturn($service);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'Hermiq skill consolidation pass failed: model down',
			$this->callback(static fn (array $context): bool => $context['exception'] instanceof RuntimeException)
		);

		$this->runJob($this->job($container, $logger));
	}

	public function testAServiceThatCannotBeResolvedIsLoggedNotThrown(): void {
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no such service'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('no such service'),
			$this->anything()
		);

		$this->runJob($this->job($container, $logger));
	}
}

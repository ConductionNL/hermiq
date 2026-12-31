<?php

/**
 * The daily curator job curates skill lifecycle first, then proposes merging the
 * duplicates among the skills that stay active.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/skills-marketplace/spec.md#requirement-the-curator-shall-propose-merging-duplicate-skills
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\BackgroundJob;

use OCA\Hermiq\BackgroundJob\SkillCuratorTask;
use OCA\Hermiq\Kernel\Contracts\SkillMarketplaceServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillMergeServiceInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

#[CoversClass(\OCA\Hermiq\BackgroundJob\SkillCuratorTask::class)]
final class SkillCuratorTaskTest extends TestCase {

	public function testOneRunCuratesThenProposesMerges(): void {
		$calls = [];
		$marketplace = $this->createMock(SkillMarketplaceServiceInterface::class);
		$marketplace->expects(self::once())->method('curate')->willReturnCallback(function () use (&$calls): array {
			$calls[] = 'curate';

			return [];
		});
		$merge = $this->createMock(SkillMergeServiceInterface::class);
		$merge->expects(self::once())->method('proposeMerges')->willReturnCallback(function () use (&$calls): array {
			$calls[] = 'proposeMerges';

			return [];
		});
		$job = new SkillCuratorTask($this->createStub(ITimeFactory::class), $marketplace, $merge);

		(new ReflectionMethod($job, 'run'))->invoke($job, null);

		self::assertSame(['curate', 'proposeMerges'], $calls);
	}

	public function testTheJobRunsOnceADayAndNeverInParallel(): void {
		$job = new SkillCuratorTask(
			$this->createStub(ITimeFactory::class),
			$this->createStub(SkillMarketplaceServiceInterface::class),
			$this->createStub(SkillMergeServiceInterface::class)
		);

		self::assertSame(86400, (new ReflectionProperty($job, 'interval'))->getValue($job));
		self::assertFalse((new ReflectionProperty($job, 'allowParallelRuns'))->getValue($job));
	}
}

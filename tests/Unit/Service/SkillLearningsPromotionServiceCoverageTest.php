<?php

/**
 * SkillLearningsPromotionService: an unloadable catalogue, stray rows and malformed files.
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
 * @spec openspec/specs/skill-learnings/spec.md#requirement-promotion-is-a-mechanical-two-stage-background-pass
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Hermiq\Service\SkillLearningsCaptureService;
use OCA\Hermiq\Service\SkillLearningsPromotionService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * The promotion pass never fails on a bad catalogue.
 */
#[CoversClass(\OCA\Hermiq\Service\SkillLearningsPromotionService::class)]
final class SkillLearningsPromotionServiceCoverageTest extends TestCase {

	/**
	 * A catalogue that cannot be loaded is logged and ends the pass.
	 *
	 * @return void
	 */
	public function testAnUnloadableCatalogueIsLogged(): void {
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('findAll')->willThrowException(new RuntimeException('db down'));
		$capture = $this->createMock(originalClassName: SkillLearningsCaptureService::class);
		$capture->expects($this->never())->method('fileContent');
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with($this->stringContains('could not load skills: db down'));

		(new SkillLearningsPromotionService($objects, $capture, $logger))->promoteAll();
	}//end testAnUnloadableCatalogueIsLogged()

	/**
	 * Rows that are not skill entities are skipped; a skill whose files are not a list is read as none.
	 *
	 * @return void
	 */
	public function testStrayRowsAndMalformedFilesAreTolerated(): void {
		$skill = new ObjectEntity();
		$skill->setUuid('s1');
		$skill->setObject(['files' => 'not a list']);
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('findAll')->willReturn(['stray', $skill]);
		$objects->expects($this->never())->method('saveObject');
		$capture = $this->createMock(originalClassName: SkillLearningsCaptureService::class);
		$capture->expects($this->once())->method('fileContent')
			->with([], SkillLearningsCaptureService::CANDIDATES_FILE)->willReturn('');
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		(new SkillLearningsPromotionService($objects, $capture, $logger))->promoteAll();
	}//end testStrayRowsAndMalformedFilesAreTolerated()

	/**
	 * The clock is the current moment in UTC.
	 *
	 * @return void
	 */
	public function testTheClockIsUtcNow(): void {
		$service = new SkillLearningsPromotionService(
			$this->createMock(originalClassName: ObjectService::class),
			$this->createMock(originalClassName: SkillLearningsCaptureService::class),
			$this->createMock(originalClassName: LoggerInterface::class)
		);
		$now = (new ReflectionMethod($service, 'now'))->invoke($service);

		$this->assertInstanceOf(DateTimeImmutable::class, $now);
		$this->assertSame('UTC', $now->getTimezone()->getName());
		$this->assertEqualsWithDelta(time(), $now->getTimestamp(), 5);
	}//end testTheClockIsUtcNow()
}//end class

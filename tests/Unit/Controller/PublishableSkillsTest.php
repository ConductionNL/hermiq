<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\PublishableSkills;
use OCA\Hermiq\Kernel\Contracts\SkillServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A bundle publish collects one payload and one outcome per requested skill, in request order.
 *
 * @covers \OCA\Hermiq\Controller\PublishableSkills
 */
final class PublishableSkillsTest extends TestCase {
	private SkillServiceInterface $skillService;

	private LoggerInterface $logger;

	private PublishableSkills $publishable;

	protected function setUp(): void {
		$this->skillService = $this->createMock(SkillServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->publishable = new PublishableSkills($this->skillService, $this->logger);
	}

	private function skill(array $object): ObjectEntity {
		$skill = $this->createMock(ObjectEntity::class);
		$skill->method('getObject')->willReturn($object);
		return $skill;
	}

	public function testAPublishedSkillCarriesItsFileSelectionAndCountsItsFiles(): void {
		$this->skillService->method('getSkill')->with('s1')->willReturn($this->skill(['name' => 'summariser']));
		$this->skillService->method('publishFileSelection')->with('s1')->willReturn(['SKILL.md', 'notes.md']);

		$result = $this->publishable->collect(['s1']);

		$this->assertSame([['name' => 'summariser', 'files' => ['SKILL.md', 'notes.md']]], $result['payloads']);
		$this->assertSame([['name' => 'summariser', 'files' => 2, 'outcome' => 'published']], $result['outcomes']);
	}

	public function testASkillWithoutAFileSelectionPublishesNoFiles(): void {
		$this->skillService->method('getSkill')->willReturn($this->skill(['name' => 'empty']));
		$this->skillService->method('publishFileSelection')->willReturn(null);

		$result = $this->publishable->collect(['s1']);

		$this->assertSame([], $result['payloads'][0]['files']);
		$this->assertSame(0, $result['outcomes'][0]['files']);
	}

	public function testAMissingSkillIsReportedUnderItsIdAndNotPublished(): void {
		$this->skillService->method('getSkill')->willThrowException(new DoesNotExistException('gone'));
		$this->logger->expects($this->never())->method('error');

		$result = $this->publishable->collect(['gone-1']);

		$this->assertSame([], $result['payloads']);
		$this->assertSame([['name' => 'gone-1', 'outcome' => 'not_found']], $result['outcomes']);
	}

	public function testAServiceThatReturnsNothingIsReportedAsNotFound(): void {
		$this->skillService->method('getSkill')->willReturn(null);

		$this->assertSame([['name' => 'x', 'outcome' => 'not_found']], $this->publishable->collect(['x'])['outcomes']);
	}

	public function testAFailingReadIsLoggedAndReportedAsFailed(): void {
		$this->skillService->method('getSkill')->willThrowException(new RuntimeException('register offline'));
		$this->logger->expects($this->once())->method('error')->with($this->stringContains('resolving skill "s9" failed: register offline'));

		$result = $this->publishable->collect(['s9']);

		$this->assertSame([], $result['payloads']);
		$this->assertSame([['name' => 's9', 'outcome' => 'failed']], $result['outcomes']);
	}

	public function testOutcomesFollowTheRequestOrderAcrossMixedResults(): void {
		$this->skillService->method('getSkill')->willReturnCallback(function (string $id): ObjectEntity {
			if ($id === 'b') {
				throw new DoesNotExistException('gone');
			}
			return $this->skill(['name' => 'skill-' . $id]);
		});
		$this->skillService->method('publishFileSelection')->willReturn(['SKILL.md']);

		$result = $this->publishable->collect(['a', 'b', 'c']);

		$this->assertSame(['skill-a', 'b', 'skill-c'], array_column($result['outcomes'], 'name'));
		$this->assertSame(['published', 'not_found', 'published'], array_column($result['outcomes'], 'outcome'));
		$this->assertCount(2, $result['payloads']);
	}

	public function testNoRequestedSkillsGivesEmptyResults(): void {
		$this->assertSame(['payloads' => [], 'outcomes' => []], $this->publishable->collect([]));
	}
}

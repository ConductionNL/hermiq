<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\SkillOwnership;
use OCA\Hermiq\Kernel\Contracts\SeedCustodyServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IUser;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Skill ownership answers 401 with no user and 404 for a skill that is absent, invisible or not theirs.
 *
 * @covers \OCA\Hermiq\Controller\SkillOwnership
 */
final class SkillOwnershipTest extends TestCase {
	private SkillServiceInterface $skillService;

	private SeedCustodyServiceInterface $seedCustody;

	private SkillOwnership $ownership;

	protected function setUp(): void {
		$this->skillService = $this->createMock(SkillServiceInterface::class);
		$this->seedCustody = $this->createMock(SeedCustodyServiceInterface::class);
		$this->ownership = new SkillOwnership($this->skillService, $this->seedCustody);
	}

	private function skillOwnedBy(string $owner): ObjectEntity {
		$skill = $this->createMock(ObjectEntity::class);
		$skill->method('getOwner')->willReturn($owner);
		return $skill;
	}

	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	public function testWithoutAUserTheAnswerIs401(): void {
		$result = $this->ownership->ownedBy(null, 'skill-1');

		$this->assertSame(401, $result->getStatus());
		$this->assertSame(['error' => 'Unauthenticated'], $result->getData());
	}

	public function testTheOwnerGetsTheSkill(): void {
		$skill = $this->skillOwnedBy('alice');
		$this->skillService->method('getSkill')->with('skill-1')->willReturn($skill);
		$this->seedCustody->method('actsAsOwner')->with('alice', 'alice')->willReturn(true);

		$this->assertSame($skill, $this->ownership->ownedBy($this->user('alice'), 'skill-1'));
	}

	public function testANonOwnerGetsTheSameAnswerAsAMissingSkill(): void {
		$this->skillService->method('getSkill')->willReturn($this->skillOwnedBy('alice'));
		$this->seedCustody->method('actsAsOwner')->willReturn(false);

		$result = $this->ownership->ownedBy($this->user('bob'), 'skill-1');

		$this->assertSame(404, $result->getStatus());
		$this->assertSame(['error' => 'Skill not found'], $result->getData());
	}

	public function testAnAbsentSkillIsA404(): void {
		$this->skillService->method('getSkill')->willReturn(null);
		$this->seedCustody->expects($this->never())->method('actsAsOwner');

		$result = $this->ownership->ownedBy($this->user('alice'), 'missing');

		$this->assertSame(404, $result->getStatus());
	}

	public function testOwnedIsNullWhenTheCustodyCheckRefuses(): void {
		$this->skillService->method('getSkill')->willReturn($this->skillOwnedBy('__system__'));
		$this->seedCustody->method('actsAsOwner')->with('__system__', 'bob')->willReturn(false);

		$this->assertNull($this->ownership->owned('seeded', 'bob'));
	}

	public function testAnAdminActingAsCustodianOwnsASeededSkill(): void {
		$skill = $this->skillOwnedBy('__system__');
		$this->skillService->method('getSkill')->willReturn($skill);
		$this->seedCustody->method('actsAsOwner')->with('__system__', 'admin')->willReturn(true);

		$this->assertSame($skill, $this->ownership->owned('seeded', 'admin'));
	}

	public function testAFailingReadMakesTheSkillInvisibleInsteadOfThrowing(): void {
		$this->skillService->method('getSkill')->willThrowException(new RuntimeException('register offline'));

		$this->assertNull($this->ownership->visible('skill-1'));
		$this->assertNull($this->ownership->owned('skill-1', 'alice'));
	}

	public function testAVisibleSkillIsReturnedWithoutAnOwnerCheck(): void {
		$skill = $this->skillOwnedBy('alice');
		$this->skillService->method('getSkill')->willReturn($skill);
		$this->seedCustody->expects($this->never())->method('actsAsOwner');

		$this->assertSame($skill, $this->ownership->visible('skill-1'));
	}
}

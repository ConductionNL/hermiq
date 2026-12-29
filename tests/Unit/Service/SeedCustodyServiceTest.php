<?php

/**
 * Pins who may act as the owner of an object: the owner, or an admin for a system-seeded one.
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
 * @spec openspec/specs/skill-maturity/spec.md#requirement-the-qualify-endpoint-is-owner-guarded-and-returns-a-scorecard
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\SeedCustodyService;
use OCP\IGroupManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(SeedCustodyService::class)]
class SeedCustodyServiceTest extends TestCase {

	/**
	 * The instance-admin check, set per test.
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager $groupManager;

	/**
	 * A service over a group manager that is asked about admins only when told to.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->groupManager = $this->createMock(IGroupManager::class);
	}//end setUp()

	/**
	 * The stored owner acts as the owner, without any admin lookup.
	 *
	 * @return void
	 */
	public function testTheStoredOwnerActsAsTheOwner(): void {
		$this->groupManager->expects($this->never())->method('isAdmin');

		$this->assertTrue(condition: (new SeedCustodyService(groupManager: $this->groupManager))->actsAsOwner(owner: 'alice', uid: 'alice'));
	}//end testTheStoredOwnerActsAsTheOwner()

	/**
	 * Another user, an empty uid and a missing owner do not act as the owner.
	 *
	 * @return void
	 */
	public function testSomeoneElseAnEmptyUidAndAMissingOwnerDoNot(): void {
		$this->groupManager->expects($this->never())->method('isAdmin');
		$service = new SeedCustodyService(groupManager: $this->groupManager);

		$this->assertFalse(condition: $service->actsAsOwner(owner: 'alice', uid: 'bob'));
		$this->assertFalse(condition: $service->actsAsOwner(owner: '', uid: ''));
		$this->assertFalse(condition: $service->actsAsOwner(owner: null, uid: ''));
		$this->assertFalse(condition: $service->actsAsOwner(owner: null, uid: 'bob'));
	}//end testSomeoneElseAnEmptyUidAndAMissingOwnerDoNot()

	/**
	 * A system-seeded object is acted on by an instance admin, and by nobody else.
	 *
	 * @return void
	 */
	public function testASystemSeededObjectBelongsToAnInstanceAdminOnly(): void {
		$this->groupManager->method('isAdmin')->willReturnCallback(static fn (string $uid): bool => $uid === 'admin');
		$service = new SeedCustodyService(groupManager: $this->groupManager);

		$this->assertTrue(condition: $service->actsAsOwner(owner: SeedCustodyService::SYSTEM_OWNER, uid: 'admin'));
		$this->assertFalse(condition: $service->actsAsOwner(owner: SeedCustodyService::SYSTEM_OWNER, uid: 'bob'));
	}//end testASystemSeededObjectBelongsToAnInstanceAdminOnly()

	/**
	 * Being an admin is not enough for an object another user owns.
	 *
	 * @return void
	 */
	public function testAnAdminDoesNotActAsTheOwnerOfAnotherUsersObject(): void {
		$this->groupManager->method('isAdmin')->willReturn(true);

		$this->assertFalse(condition: (new SeedCustodyService(groupManager: $this->groupManager))->actsAsOwner(owner: 'alice', uid: 'admin'));
	}//end testAnAdminDoesNotActAsTheOwnerOfAnotherUsersObject()
}//end class

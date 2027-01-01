<?php

/**
 * Who may act as the owner of an owner-guarded object.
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
 * @spec openspec/specs/skill-maturity/spec.md#requirement-the-qualify-endpoint-is-owner-guarded-and-returns-a-scorecard
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\SeedCustodyService;
use OCP\IGroupManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The owner may act, an instance admin may act on a system-seeded object, and
 * everyone else is a mismatch.
 */
#[CoversClass(SeedCustodyService::class)]
final class SeedCustodyServiceTest extends TestCase {

	/**
	 * Build the service with a group manager that answers the admin check.
	 *
	 * @param bool $isAdmin Whether the user is an instance admin.
	 *
	 * @return SeedCustodyService
	 */
	private function service(bool $isAdmin): SeedCustodyService {
		$groups = $this->createStub(type: IGroupManager::class);
		$groups->method('isAdmin')->willReturn($isAdmin);

		return new SeedCustodyService(groupManager: $groups);
	}//end service()

	/**
	 * The stored owner may act as the owner, admin or not.
	 *
	 * @return void
	 */
	public function testTheOwnerActsAsOwner(): void {
		self::assertTrue(condition: $this->service(isAdmin: false)->actsAsOwner(owner: 'alice', uid: 'alice'));
	}//end testTheOwnerActsAsOwner()

	/**
	 * Another user, an empty uid and a missing owner are mismatches, even for an admin.
	 *
	 * @return void
	 */
	public function testOthersAreMismatches(): void {
		$service = $this->service(isAdmin: true);

		self::assertFalse(condition: $service->actsAsOwner(owner: 'alice', uid: 'bob'));
		self::assertFalse(condition: $service->actsAsOwner(owner: '', uid: ''));
		self::assertFalse(condition: $service->actsAsOwner(owner: null, uid: ''));
		self::assertFalse(condition: $service->actsAsOwner(owner: null, uid: 'bob'));
	}//end testOthersAreMismatches()

	/**
	 * A system-seeded object is actionable by an instance admin and nobody else.
	 *
	 * @return void
	 */
	public function testSystemSeededObjectsBelongToInstanceAdmins(): void {
		self::assertTrue(condition: $this->service(isAdmin: true)->actsAsOwner(owner: SeedCustodyService::SYSTEM_OWNER, uid: 'root'));
		self::assertFalse(condition: $this->service(isAdmin: false)->actsAsOwner(owner: SeedCustodyService::SYSTEM_OWNER, uid: 'bob'));
	}//end testSystemSeededObjectsBelongToInstanceAdmins()
}//end class

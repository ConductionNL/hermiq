<?php

/**
 * Hermiq organisation administrators: who may administer an organisation.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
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
 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-scope-budget-guardrails-soft-threshold-and-hard-cap
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\OrganisationAdministrators;
use OCA\Hermiq\Controller\OrganisationPolicyGate;
use OCA\OpenRegister\Db\Organisation;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for the organisation administrators rule.
 */
#[CoversClass(OrganisationAdministrators::class)]
#[UsesClass(OrganisationPolicyGate::class)]
class OrganisationAdministratorsTest extends TestCase {

	/**
	 * The group manager double.
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager $groups;

	/**
	 * The organisation mapper double.
	 *
	 * @var OrganisationMapper&MockObject
	 */
	private OrganisationMapper $organisations;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->groups        = $this->createMock(type: IGroupManager::class);
		$this->organisations = $this->createMock(type: OrganisationMapper::class);
	}//end setUp()

	/**
	 * Build the rule under test.
	 *
	 * @return OrganisationAdministrators
	 */
	private function rule(): OrganisationAdministrators {
		return new OrganisationAdministrators(groupManager: $this->groups, organisationMapper: $this->organisations);
	}//end rule()

	/**
	 * A user double with the given uid.
	 *
	 * @param string $uid The uid.
	 *
	 * @return IUser
	 */
	private function user(string $uid): IUser {
		$user = $this->createStub(type: IUser::class);
		$user->method('getUID')->willReturn($uid);

		return $user;
	}//end user()

	/**
	 * An organisation owned by the given uid.
	 *
	 * @param string $owner The owner uid.
	 *
	 * @return Organisation
	 */
	private function organisationOwnedBy(string $owner): Organisation {
		$organisation = new Organisation();
		$organisation->setOwner($owner);

		return $organisation;
	}//end organisationOwnedBy()

	/**
	 * An empty organisation is refused before any group or owner lookup.
	 *
	 * @return void
	 */
	public function testAnEmptyOrganisationIsRefusedBeforeAnyLookup(): void {
		$this->groups->expects($this->never())->method('isAdmin');
		$this->organisations->expects($this->never())->method('findByUuid');

		$this->assertFalse(condition: $this->rule()->mayAdminister(organisation: '', user: $this->user(uid: 'anyone')));
	}//end testAnEmptyOrganisationIsRefusedBeforeAnyLookup()

	/**
	 * An instance admin passes without the owner lookup being made.
	 *
	 * @return void
	 */
	public function testAnInstanceAdminPassesWithoutTheOwnerLookup(): void {
		$this->groups->method('isAdmin')->with('root')->willReturn(true);
		$this->organisations->expects($this->never())->method('findByUuid');

		$this->assertTrue(condition: $this->rule()->mayAdminister(organisation: 'org-1', user: $this->user(uid: 'root')));
	}//end testAnInstanceAdminPassesWithoutTheOwnerLookup()

	/**
	 * The owner of the organisation passes, another user does not.
	 *
	 * @return void
	 */
	public function testTheOwnerPassesAndAnotherUserDoesNot(): void {
		$this->groups->method('isAdmin')->willReturn(false);
		$this->organisations->method('findByUuid')->with('org-1')->willReturn($this->organisationOwnedBy(owner: 'alice'));

		$this->assertTrue(condition: $this->rule()->mayAdminister(organisation: 'org-1', user: $this->user(uid: 'alice')));
		$this->assertFalse(condition: $this->rule()->mayAdminister(organisation: 'org-1', user: $this->user(uid: 'bob')));
	}//end testTheOwnerPassesAndAnotherUserDoesNot()

	/**
	 * An organisation that cannot be found is refused for a user who is not an admin.
	 *
	 * @return void
	 */
	public function testAMissingOrganisationIsRefusedForANonAdmin(): void {
		$this->groups->method('isAdmin')->willReturn(false);
		$this->organisations->method('findByUuid')->willThrowException(new RuntimeException('not found'));

		$this->assertFalse(condition: $this->rule()->mayAdminister(organisation: 'org-9', user: $this->user(uid: 'alice')));
	}//end testAMissingOrganisationIsRefusedForANonAdmin()
}//end class

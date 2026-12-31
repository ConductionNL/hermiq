<?php

/**
 * Administering an organisation's policy is for an instance admin or the owner of
 * that organisation; the instance-wide default is for an instance admin only.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/agent-guardrails/spec.md#requirement-guardrail-policy-administration-is-authorization-guarded
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\OrganisationPolicyGate;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Organisation;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Controller\OrganisationPolicyGate::class)]
final class OrganisationPolicyGateTest extends TestCase {

	/**
	 * The user ids that are instance admins in the current test.
	 *
	 * @var array<int, string>
	 */
	private array $admins = [];

	private function gate(OrganisationMapper $organisations): OrganisationPolicyGate {
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(fn (string $uid): bool => in_array($uid, $this->admins, true));

		return new OrganisationPolicyGate($groups, $organisations);
	}

	private function user(string $uid, bool $isAdmin): IUser {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($uid);
		if ($isAdmin === true) {
			$this->admins[] = $uid;
		}

		return $user;
	}

	private function organisationOwnedBy(string $owner): Organisation {
		$organisation = new Organisation();
		$organisation->setOwner($owner);

		return $organisation;
	}

	private function policyOf(string $organisation): ObjectEntity {
		$policy = new ObjectEntity();
		$policy->setOrganisation($organisation);

		return $policy;
	}

	public function testTheInstanceDefaultIsForAnInstanceAdminOnly(): void {
		$organisations = $this->createMock(OrganisationMapper::class);
		$organisations->expects(self::never())->method('findByUuid');
		$gate = $this->gate($organisations);

		self::assertTrue($gate->mayAdminister('', $this->user('root', true)));
		self::assertFalse($gate->mayAdminister('', $this->user('owner', false)));
	}

	public function testAnInstanceAdminMayAdministerAnyOrganisation(): void {
		$organisations = $this->createMock(OrganisationMapper::class);
		$organisations->expects(self::never())->method('findByUuid');

		self::assertTrue($this->gate($organisations)->mayAdminister('org-1', $this->user('root', true)));
	}

	public function testTheOwnerMayAdministerTheirOrganisationAndNobodyElseMay(): void {
		$organisations = $this->createStub(OrganisationMapper::class);
		$organisations->method('findByUuid')->willReturn($this->organisationOwnedBy('owner'));
		$gate = $this->gate($organisations);

		self::assertTrue($gate->mayAdminister('org-1', $this->user('owner', false)));
		self::assertFalse($gate->mayAdminister('org-1', $this->user('intruder', false)));
	}

	public function testAnUnknownOrganisationIsNotOwnedByAnyone(): void {
		$organisations = $this->createStub(OrganisationMapper::class);
		$organisations->method('findByUuid')->willThrowException(new RuntimeException('not found'));
		$gate = $this->gate($organisations);

		self::assertFalse($gate->ownsOrganisation('missing', 'owner'));
		self::assertFalse($gate->ownsOrganisation('', 'owner'));
	}

	public function testAnAdminSeesEveryPolicyAndAnOwnerOnlyTheirOwn(): void {
		$mine = $this->policyOf('org-mine');
		$theirs = $this->policyOf('org-theirs');
		$instanceWide = $this->policyOf('');
		$listAll = static fn (): array => [$mine, $theirs, $instanceWide];

		$organisations = $this->createStub(OrganisationMapper::class);
		$organisations->method('findByUuid')->willReturnCallback(
			fn (string $uuid): Organisation => $this->organisationOwnedBy($uuid === 'org-mine' ? 'owner' : 'someone-else')
		);
		$gate = $this->gate($organisations);

		self::assertSame([$mine, $theirs, $instanceWide], $gate->visiblePolicies($this->user('root', true), $listAll));
		self::assertSame([$mine], $gate->visiblePolicies($this->user('owner', false), $listAll));
	}

	public function testTheActiveOrganisationFallsBackToTheInstanceDefaultAndLogsAFailure(): void {
		$organisations = $this->createMock(OrganisationMapper::class);
		$organisations->expects(self::exactly(2))->method('getActiveOrganisationWithFallback')
			->willReturnOnConsecutiveCalls('org-1', null);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');
		$gate = $this->gate($organisations);

		self::assertSame('org-1', $gate->activeOrganisation('owner', $logger));
		self::assertSame('', $gate->activeOrganisation('owner', $logger));
	}

	public function testALookupFailureIsLoggedAndReadsAsTheInstanceDefault(): void {
		$organisations = $this->createStub(OrganisationMapper::class);
		$organisations->method('getActiveOrganisationWithFallback')->willThrowException(new RuntimeException('db down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')
			->with(self::stringContains('db down'));

		self::assertSame('', $this->gate($organisations)->activeOrganisation('owner', $logger));
	}
}

<?php

/**
 * Tests for GuardrailPolicyController::show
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\GuardrailPolicyController;
use OCA\Hermiq\Service\GuardrailPolicyService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The page that edits one policy loads it here, with the same rights check
 * as a write (declarative-pages).
 */
#[CoversClass(GuardrailPolicyController::class)]
#[UsesClass(\OCA\Hermiq\Controller\OrganisationPolicyGate::class)]
#[UsesClass(\OCA\Hermiq\Controller\GuardrailPolicyFormPayload::class)]
#[UsesClass(\OCA\Hermiq\Service\GuardrailPolicyReader::class)]
class GuardrailPolicyControllerShowTest extends TestCase {

	public function testAnAdminReadsThePolicyAsTheListShapesIt(): void {
		$entity = $this->entity(organisation: '');
		$entity->setObject(['inputFilters' => ['piiAction' => 'redact', 'promptInjectionAction' => 'block'], 'enabled' => false]);
		$policy = $this->createMock(GuardrailPolicyService::class);
		$policy->method('findById')->with('p-1')->willReturn($entity);

		$response = $this->controller(policy: $policy, isAdmin: true)->show(policyId: 'p-1');

		$this->assertSame(200, $response->getStatus());
		$read = $response->getData()['policy'];
		$this->assertSame('p-1', $read['id']);
		$this->assertSame('instance', $read['source']);
		$this->assertFalse($read['enabled']);
		$this->assertSame('redact', $read['inputPiiAction']);
		$this->assertSame('block', $read['promptInjectionAction']);
		$this->assertSame('off', $read['outputPiiAction']);
	}//end testAnAdminReadsThePolicyAsTheListShapesIt()

	public function testSomeoneWhoMayNotAdministerItReadsTheRefusal(): void {
		$policy = $this->createMock(GuardrailPolicyService::class);
		$policy->method('findById')->willReturn($this->entity(organisation: ''));

		$response = $this->controller(policy: $policy, isAdmin: false)->show(policyId: 'p-1');

		$this->assertSame(403, $response->getStatus());
		$this->assertStringContainsString('organisation owners and instance admins', $response->getData()['message']);
	}//end testSomeoneWhoMayNotAdministerItReadsTheRefusal()

	public function testAnUnknownPolicyIsNotFound(): void {
		$policy = $this->createMock(GuardrailPolicyService::class);
		$policy->method('findById')->willReturn(null);

		$this->assertSame(404, $this->controller(policy: $policy, isAdmin: true)->show(policyId: 'nope')->getStatus());
	}//end testAnUnknownPolicyIsNotFound()

	/**
	 * A stored policy for an organisation ('' is the instance default).
	 *
	 * @param string $organisation The organisation.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $organisation): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('p-1');
		$entity->setOrganisation($organisation);
		return $entity;
	}//end entity()

	public function testTheListShowsADisabledPolicyWithItsOwnValues(): void {
		$entity = $this->entity(organisation: 'org-a');
		$entity->setObject(['inputFilters' => ['piiAction' => 'block'], 'enabled' => false]);
		$policy = $this->createMock(GuardrailPolicyService::class);
		$policy->method('listAll')->willReturn([$entity]);
		$policy->expects($this->never())->method('effectivePolicyFor');

		$response = $this->controller(policy: $policy, isAdmin: true)->index();

		$this->assertSame(200, $response->getStatus());
		$row = $response->getData()['policies'][0];
		$this->assertSame('p-1', $row['id']);
		$this->assertSame('org-a', $row['organisation']);
		$this->assertSame('organisation', $row['source']);
		$this->assertFalse($row['enabled']);
		$this->assertSame('block', $row['inputFilters']['piiAction']);
	}//end testTheListShowsADisabledPolicyWithItsOwnValues()

	/**
	 * The controller for a signed-in caller.
	 *
	 * @param GuardrailPolicyService $policy  The policy service.
	 * @param bool                   $isAdmin Whether the caller is an instance admin.
	 *
	 * @return GuardrailPolicyController
	 */
	private function controller(GuardrailPolicyService $policy, bool $isAdmin): GuardrailPolicyController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('mallory');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn($isAdmin);
		$mapper = $this->createMock(OrganisationMapper::class);
		$mapper->method('findByUuid')->willThrowException(new \RuntimeException('no organisation'));

		return new GuardrailPolicyController(
			$this->createMock(IRequest::class),
			$policy,
			$session,
			$groups,
			$mapper,
			$this->createMock(LoggerInterface::class),
			$this->createMock(\OCA\Hermiq\Tenant\ManageableOrganisations::class)
		);
	}//end controller()
}//end class

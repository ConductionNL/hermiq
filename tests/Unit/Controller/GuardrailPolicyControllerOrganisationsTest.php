<?php

/**
 * Tests for GuardrailPolicyController::organisations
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
use OCA\Hermiq\Tenant\ManageableOrganisations;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The page that creates a policy offers the organisations the caller governs
 * that have no policy yet (declarative-pages).
 */
#[CoversClass(GuardrailPolicyController::class)]
class GuardrailPolicyControllerOrganisationsTest extends TestCase {

	public function testOffersTheGovernedOrganisationsWithoutAPolicy(): void {
		$policy = $this->createMock(GuardrailPolicyService::class);
		$policy->method('listAll')->willReturn([$this->entity(organisation: 'org-a'), $this->entity(organisation: '')]);
		$organisations = $this->createMock(ManageableOrganisations::class);
		$organisations->expects($this->once())->method('forUser')->with('alice', false)->willReturn([
			['id' => 'org-a', 'label' => 'Zuiddrecht'],
			['id' => 'org-b', 'label' => 'Noordwijk'],
		]);

		$response = $this->controller(policy: $policy, organisations: $organisations, isAdmin: false)->organisations();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['organisations' => [['id' => 'org-b', 'label' => 'Noordwijk']]], $response->getData());
	}//end testOffersTheGovernedOrganisationsWithoutAPolicy()

	public function testAnInstanceAdminIsAskedForAsAdmin(): void {
		$policy = $this->createMock(GuardrailPolicyService::class);
		$policy->method('listAll')->willReturn([]);
		$organisations = $this->createMock(ManageableOrganisations::class);
		$organisations->expects($this->once())->method('forUser')->with('alice', true)->willReturn([['id' => 'org-a', 'label' => 'Zuiddrecht']]);

		$response = $this->controller(policy: $policy, organisations: $organisations, isAdmin: true)->organisations();

		$this->assertSame([['id' => 'org-a', 'label' => 'Zuiddrecht']], $response->getData()['organisations']);
	}//end testAnInstanceAdminIsAskedForAsAdmin()

	public function testRefusesAnAnonymousCaller(): void {
		$response = $this->controller(
			policy: $this->createMock(GuardrailPolicyService::class),
			organisations: $this->createMock(ManageableOrganisations::class),
			isAdmin: false,
			signedIn: false
		)->organisations();

		$this->assertSame(401, $response->getStatus());
	}//end testRefusesAnAnonymousCaller()

	public function testAFailedPolicyReadIsAServerError(): void {
		$policy = $this->createMock(GuardrailPolicyService::class);
		$policy->method('listAll')->willThrowException(new RuntimeException('store down'));

		$response = $this->controller(policy: $policy, organisations: $this->createMock(ManageableOrganisations::class), isAdmin: false)->organisations();

		$this->assertSame(500, $response->getStatus());
	}//end testAFailedPolicyReadIsAServerError()

	/**
	 * A policy object of an organisation.
	 *
	 * @param string $organisation The organisation id ('' for the instance default).
	 *
	 * @return ObjectEntity The policy.
	 */
	private function entity(string $organisation): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setOrganisation($organisation === '' ? null : $organisation);
		return $entity;
	}//end entity()

	/**
	 * The controller for user `alice`.
	 *
	 * @param GuardrailPolicyService  $policy        The policy service.
	 * @param ManageableOrganisations $organisations The governed organisations.
	 * @param bool                    $isAdmin       Whether alice is an instance admin.
	 * @param bool                    $signedIn      Whether anyone is signed in.
	 *
	 * @return GuardrailPolicyController The controller.
	 */
	private function controller(GuardrailPolicyService $policy, ManageableOrganisations $organisations, bool $isAdmin, bool $signedIn=true): GuardrailPolicyController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($signedIn === true ? $user : null);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->with('alice')->willReturn($isAdmin);

		return new GuardrailPolicyController(
			$this->createMock(IRequest::class),
			$policy,
			$session,
			$groups,
			$this->createMock(OrganisationMapper::class),
			$this->createMock(LoggerInterface::class),
			$organisations
		);
	}//end controller()
}//end class

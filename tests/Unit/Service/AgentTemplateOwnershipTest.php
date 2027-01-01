<?php

/**
 * Tests the write guard of the agent template routes.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-template-gallery/spec.md#requirement-an-agenttemplate-carries-no-secrets-and-no-tenant-data
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Kernel\Contracts\SeedCustodyServiceInterface;
use OCA\Hermiq\Service\AgentTemplateOwnership;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A caller writes a template only when the owner check says so, and every other path refuses.
 *
 * @spec openspec/specs/agent-template-gallery/spec.md#requirement-an-agenttemplate-carries-no-secrets-and-no-tenant-data
 */
class AgentTemplateOwnershipTest extends TestCase {

	/**
	 * Mock user session.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession $userSession;

	/**
	 * Mock ObjectService.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objectService;

	/**
	 * Mock seed custody check.
	 *
	 * @var SeedCustodyServiceInterface&MockObject
	 */
	private SeedCustodyServiceInterface $seedCustody;

	/**
	 * Mock logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Wire fresh mocks before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->userSession   = $this->createMock(IUserSession::class);
		$this->objectService = $this->createMock(ObjectService::class);
		$this->seedCustody   = $this->createMock(SeedCustodyServiceInterface::class);
		$this->logger        = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * Build the guard with the current mocks.
	 *
	 * @return AgentTemplateOwnership
	 */
	private function guard(): AgentTemplateOwnership {
		return new AgentTemplateOwnership(
			userSession: $this->userSession,
			objectService: $this->objectService,
			seedCustody: $this->seedCustody,
			logger: $this->logger,
		);
	}//end guard()

	/**
	 * Sign a user in.
	 *
	 * @param string $uid The user id.
	 *
	 * @return void
	 */
	private function signIn(string $uid): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->userSession->method('getUser')->willReturn($user);
	}//end signIn()

	/**
	 * Nobody signed in: no write, and the register is never read.
	 *
	 * @return void
	 */
	public function testAnonymousCallerMayNotWrite(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->objectService->expects($this->never())->method('find');

		$this->assertFalse($this->guard()->mayWrite('tpl-1'));
	}//end testAnonymousCallerMayNotWrite()

	/**
	 * A failed lookup is refused and logged, never rethrown.
	 *
	 * @return void
	 */
	public function testLookupFailureIsRefusedAndLogged(): void {
		$this->signIn('alice');
		$this->objectService->method('find')->willThrowException(new RuntimeException('absent'));
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('tpl-1'));
		$this->seedCustody->expects($this->never())->method('actsAsOwner');

		$this->assertFalse($this->guard()->mayWrite('tpl-1'));
	}//end testLookupFailureIsRefusedAndLogged()

	/**
	 * A missing template (not an object) is refused without the owner check.
	 *
	 * @return void
	 */
	public function testMissingTemplateIsRefused(): void {
		$this->signIn('alice');
		$this->objectService->method('find')->willReturn(null);
		$this->seedCustody->expects($this->never())->method('actsAsOwner');

		$this->assertFalse($this->guard()->mayWrite('tpl-1'));
	}//end testMissingTemplateIsRefused()

	/**
	 * The owner check decides: the template's owner and the caller are handed to it.
	 *
	 * @return void
	 */
	public function testOwnerCheckDecidesTheOutcome(): void {
		$this->signIn('alice');
		$template = $this->createMock(ObjectEntity::class);
		$template->method('getOwner')->willReturn('bob');
		$this->objectService->method('find')->willReturn($template);
		$this->seedCustody->expects($this->exactly(2))->method('actsAsOwner')
			->with('bob', 'alice')
			->willReturnOnConsecutiveCalls(true, false);

		$this->assertTrue($this->guard()->mayWrite('tpl-1'));
		$this->assertFalse($this->guard()->mayWrite('tpl-1'));
	}//end testOwnerCheckDecidesTheOutcome()
}//end class

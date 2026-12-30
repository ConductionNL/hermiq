<?php

/**
 * Who may change or delete an agent template.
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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A write needs a signed-in user and a template that is found, and then the
 * owner-or-custodian check decides.
 */
#[CoversClass(AgentTemplateOwnership::class)]
final class AgentTemplateOwnershipTest extends TestCase {

	/**
	 * The user session.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession $session;

	/**
	 * The OpenRegister object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * The owner-or-custodian check.
	 *
	 * @var SeedCustodyServiceInterface&MockObject
	 */
	private SeedCustodyServiceInterface $custody;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Build the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->session = $this->createMock(type: IUserSession::class);
		$this->objects = $this->createMock(type: ObjectService::class);
		$this->custody = $this->createMock(type: SeedCustodyServiceInterface::class);
		$this->logger  = $this->createMock(type: LoggerInterface::class);
	}//end setUp()

	/**
	 * Build the guard under test.
	 *
	 * @return AgentTemplateOwnership
	 */
	private function guard(): AgentTemplateOwnership {
		return new AgentTemplateOwnership(
			userSession: $this->session,
			objectService: $this->objects,
			seedCustody: $this->custody,
			logger: $this->logger
		);
	}//end guard()

	/**
	 * Sign a user in.
	 *
	 * @param string $uid The user's uid.
	 *
	 * @return void
	 */
	private function signIn(string $uid): void {
		$user = $this->createStub(type: IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->session->method('getUser')->willReturn($user);
	}//end signIn()

	/**
	 * Nobody signed in may write, and nothing is read.
	 *
	 * @return void
	 */
	public function testNobodySignedInMayNotWrite(): void {
		$this->session->method('getUser')->willReturn(null);
		$this->objects->expects($this->never())->method('find');

		self::assertFalse(condition: $this->guard()->mayWrite(templateId: 'tpl-1'));
	}//end testNobodySignedInMayNotWrite()

	/**
	 * A lookup that throws is logged and refused.
	 *
	 * @return void
	 */
	public function testAFailedLookupIsLoggedAndRefused(): void {
		$this->signIn(uid: 'alice');
		$this->objects->method('find')->willThrowException(new RuntimeException('absent'));
		$this->logger->expects($this->once())->method('warning');
		$this->custody->expects($this->never())->method('actsAsOwner');

		self::assertFalse(condition: $this->guard()->mayWrite(templateId: 'tpl-1'));
	}//end testAFailedLookupIsLoggedAndRefused()

	/**
	 * Something that is not an object is refused.
	 *
	 * @return void
	 */
	public function testAMissingObjectIsRefused(): void {
		$this->signIn(uid: 'alice');
		$this->objects->method('find')->willReturn(null);
		$this->custody->expects($this->never())->method('actsAsOwner');

		self::assertFalse(condition: $this->guard()->mayWrite(templateId: 'tpl-1'));
	}//end testAMissingObjectIsRefused()

	/**
	 * The owner-or-custodian check decides for a found template.
	 *
	 * @return void
	 */
	public function testTheOwnerCheckDecidesForAFoundTemplate(): void {
		$this->signIn(uid: 'alice');
		$template = $this->createStub(type: ObjectEntity::class);
		$template->method('getOwner')->willReturn('alice');
		$this->objects->method('find')->willReturn($template);
		$this->custody->expects($this->exactly(count: 2))
			->method('actsAsOwner')
			->with('alice', 'alice')
			->willReturnCallback(callback: static function (?string $owner, string $uid): bool { static $calls = 0; return ++$calls === 1; });

		$guard = $this->guard();

		self::assertTrue(condition: $guard->mayWrite(templateId: 'tpl-1'));
		self::assertFalse(condition: $guard->mayWrite(templateId: 'tpl-1'));
	}//end testTheOwnerCheckDecidesForAFoundTemplate()
}//end class

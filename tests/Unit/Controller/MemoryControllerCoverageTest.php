<?php

/**
 * Coverage tests for MemoryController's default consolidation and session guard.
 *
 * Consolidating without explicit entries de-duplicates the current entries by
 * text, skipping malformed ones; a session that loses its user between the
 * authentication check and the agent lookup is refused as not found.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\MemoryController;
use OCA\Hermiq\Kernel\Contracts\AgentAccessServiceInterface;
use OCA\Hermiq\Kernel\Contracts\MemoryServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Default-consolidation and session-race coverage for the memory controller.
 */
#[CoversClass(\OCA\Hermiq\Controller\MemoryController::class)]
class MemoryControllerCoverageTest extends TestCase {

	private MemoryServiceInterface&MockObject $memory;
	private AgentAccessServiceInterface&MockObject $access;
	private IUserSession&MockObject $session;
	private IUser&MockObject $user;

	/**
	 * The owner of agent-1 is signed in.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->memory = $this->createMock(MemoryServiceInterface::class);
		$this->access = $this->createMock(AgentAccessServiceInterface::class);
		$this->session = $this->createMock(IUserSession::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');
	}//end setUp()

	/**
	 * The controller under test; the request carries no `entries`.
	 *
	 * @return MemoryController
	 */
	private function controller(): MemoryController {
		return new MemoryController(
			$this->createMock(IRequest::class),
			$this->memory,
			$this->session,
			$this->createMock(LoggerInterface::class),
			$this->access
		);
	}//end controller()

	/**
	 * A Memory object with the given entries value.
	 *
	 * @param mixed $entries The stored entries.
	 *
	 * @return ObjectEntity
	 */
	private function memoryObject(mixed $entries): ObjectEntity {
		$object = new ObjectEntity();
		$object->setUuid('mem-1');
		$object->setObject(['entries' => $entries]);
		return $object;
	}//end memoryObject()

	public function testConsolidationWithoutEntriesDedupesTheCurrentEntriesByText(): void {
		$this->session->method('getUser')->willReturn($this->user);
		$this->access->method('loadModifiableAgent')->willReturn(new ObjectEntity());
		$this->memory->method('getMemory')->with('agent-1')->willReturn(
			$this->memoryObject(
				[
					['id' => 'e1', 'text' => 'likes tea'],
					'not an entry',
					['id' => 'e2'],
					['id' => 'e3', 'text' => 'likes tea'],
					['id' => 'e4', 'text' => 'lives in Utrecht'],
				]
			)
		);
		$this->memory->expects($this->once())->method('consolidateMemory')
			->with(
				'agent-1',
				[
					['id' => 'e1', 'text' => 'likes tea'],
					['id' => 'e4', 'text' => 'lives in Utrecht'],
				]
			)
			->willReturn($this->memoryObject([]));

		$response = $this->controller()->consolidate('agent-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('mem-1', $response->getData()['uuid']);
	}//end testConsolidationWithoutEntriesDedupesTheCurrentEntriesByText()

	public function testConsolidationOfMalformedEntriesStartsEmpty(): void {
		$this->session->method('getUser')->willReturn($this->user);
		$this->access->method('loadModifiableAgent')->willReturn(new ObjectEntity());
		$this->memory->method('getMemory')->willReturn($this->memoryObject('garbage'));
		$this->memory->expects($this->once())->method('consolidateMemory')
			->with('agent-1', [])
			->willReturn($this->memoryObject([]));

		$this->assertSame(Http::STATUS_OK, $this->controller()->consolidate('agent-1')->getStatus());
	}//end testConsolidationOfMalformedEntriesStartsEmpty()

	public function testAWriteWhoseUserVanishesBeforeTheOwnershipCheckIs404(): void {
		$this->session->method('getUser')->willReturnOnConsecutiveCalls($this->user, null);
		$this->access->expects($this->never())->method('loadModifiableAgent');
		$this->memory->expects($this->never())->method('consolidateMemory');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->consolidate('agent-1')->getStatus());
	}//end testAWriteWhoseUserVanishesBeforeTheOwnershipCheckIs404()

	public function testAReadWhoseUserVanishesBeforeTheAccessCheckIs404(): void {
		$this->session->method('getUser')->willReturnOnConsecutiveCalls($this->user, null);
		$this->access->expects($this->never())->method('loadAccessibleAgent');
		$this->memory->expects($this->never())->method('getMemory');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->memory('agent-1')->getStatus());
	}//end testAReadWhoseUserVanishesBeforeTheAccessCheckIs404()
}//end class

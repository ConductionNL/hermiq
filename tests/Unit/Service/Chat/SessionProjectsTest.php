<?php

/**
 * Unit tests for SessionProjects.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-memory/spec.md#requirement-an-agent-has-one-shared-memory-and-a-memory-per-project-req-pmem-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Kernel\Contracts\MemoryServiceInterface;
use OCA\Hermiq\Service\Chat\SessionProjects;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A session started in project `subsidie-2027` gets that project's memory and
 * carries the key; one started outside a project is left as it was.
 */
#[CoversClass(\OCA\Hermiq\Service\Chat\SessionProjects::class)]
final class SessionProjectsTest extends TestCase {

	/**
	 * A start outside a project is returned unchanged and ensures no memory.
	 *
	 * @return void
	 */
	public function testAStartOutsideAProjectIsUnchanged(): void {
		$memory = $this->createMock(MemoryServiceInterface::class);
		$memory->expects($this->never())->method('ensureProjectMemory');
		$start = ['agentId' => 'agent-1', 'title' => 'Vraag', 'metadata' => []];

		$this->assertSame($start, (new SessionProjects(memoryService: $memory))->inProject($start, null));
	}//end testAStartOutsideAProjectIsUnchanged()

	/**
	 * A start in a project ensures the project's memory and carries its key.
	 *
	 * @return void
	 */
	public function testAStartInAProjectEnsuresItsMemoryAndCarriesTheKey(): void {
		$memory = $this->createMock(MemoryServiceInterface::class);
		$memory->expects($this->once())->method('ensureProjectMemory')
			->with('agent-1', 'subsidie-2027', 'Subsidie 2027')
			->willReturn(new ObjectEntity());
		$start = ['agentId' => 'agent-1', 'title' => 'Vraag', 'metadata' => []];

		$result = (new SessionProjects(memoryService: $memory))->inProject(
			$start,
			['projectKey' => 'subsidie-2027', 'projectName' => 'Subsidie 2027']
		);

		$this->assertSame('subsidie-2027', $result['projectKey']);
		$this->assertSame('Vraag', $result['title']);
	}//end testAStartInAProjectEnsuresItsMemoryAndCarriesTheKey()

	/**
	 * Without a memory service the key is still carried.
	 *
	 * @return void
	 */
	public function testWithoutAMemoryServiceTheKeyIsStillCarried(): void {
		$result = (new SessionProjects())->inProject(
			['agentId' => 'agent-1', 'title' => null, 'metadata' => null],
			['projectKey' => 'p', 'projectName' => 'P']
		);

		$this->assertSame('p', $result['projectKey']);
	}//end testWithoutAMemoryServiceTheKeyIsStillCarried()

	/**
	 * A malformed project key is answered 400 with a reason.
	 *
	 * @return void
	 */
	public function testAMalformedKeyIsAnswered400(): void {
		$response = (new SessionProjects())->invalidProjectResponse();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('Invalid project', $response->getData()['error']);
	}//end testAMalformedKeyIsAnswered400()
}//end class

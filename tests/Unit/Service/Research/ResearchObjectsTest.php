<?php

/**
 * Hermiq ResearchObjects: reading an agent or conversation for a research run.
 *
 * OpenRegister is a double; the reader is real.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Research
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

namespace OCA\Hermiq\Tests\Unit\Service\Research;

use OCA\Hermiq\Service\Research\ResearchObjects;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for ResearchObjects.
 *
 * @covers \OCA\Hermiq\Service\Research\ResearchObjects
 */
class ResearchObjectsTest extends TestCase {

	/**
	 * An object with the given data.
	 *
	 * @param array<string, mixed> $data The object's data.
	 *
	 * @return ObjectEntity The object.
	 */
	private static function entity(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);
		return $entity;
	}//end entity()

	/**
	 * An object is read from the hermiq register under the asked schema, with the caller's own rights.
	 *
	 * @return void
	 */
	public function testAnObjectIsReadFromTheHermiqRegister(): void {
		$session = self::entity(data: ['title' => 'Chat']);
		$objects = $this->createMock(type: ObjectService::class);
		$objects->expects($this->once())->method('find')
			->with(
				'c-1',
				$this->callback(
					callback: static fn (ObjectFindOptions $options): bool => $options->register === 'hermiq'
						&& $options->schema === ResearchObjects::CONVERSATION
				)
			)
			->willReturn($session);

		$this->assertSame(expected: $session, actual: (new ResearchObjects(objectService: $objects))->readable(uuid: 'c-1', schema: 'agentsession'));
	}//end testAnObjectIsReadFromTheHermiqRegister()

	/**
	 * A blank id is not looked up, and a failing or empty lookup reads as nothing.
	 *
	 * @return void
	 */
	public function testABlankIdOrAFailedLookupReadsAsNothing(): void {
		$never = $this->createMock(type: ObjectService::class);
		$never->expects($this->never())->method('find');
		$failing = $this->createStub(type: ObjectService::class);
		$failing->method('find')->willThrowException(new RuntimeException(message: 'not allowed'));
		$empty = $this->createStub(type: ObjectService::class);
		$empty->method('find')->willReturn(null);

		$this->assertNull(actual: (new ResearchObjects(objectService: $never))->readable(uuid: '', schema: 'agent'));
		$this->assertNull(actual: (new ResearchObjects(objectService: $failing))->readable(uuid: 'a-1', schema: 'agent'));
		$this->assertNull(actual: (new ResearchObjects(objectService: $empty))->readable(uuid: 'a-1', schema: 'agent'));
	}//end testABlankIdOrAFailedLookupReadsAsNothing()

	/**
	 * The agent prompt is the agent's trimmed prompt, or empty when there is no agent or no prompt.
	 *
	 * @return void
	 */
	public function testTheAgentPromptIsTrimmedOrEmpty(): void {
		$withPrompt = $this->createStub(type: ObjectService::class);
		$withPrompt->method('find')->willReturn(self::entity(data: ['prompt' => "  Be brief.\n"]));
		$withoutPrompt = $this->createStub(type: ObjectService::class);
		$withoutPrompt->method('find')->willReturn(self::entity(data: ['name' => 'Helper']));
		$missing = $this->createStub(type: ObjectService::class);
		$missing->method('find')->willReturn(null);

		$this->assertSame(expected: 'Be brief.', actual: (new ResearchObjects(objectService: $withPrompt))->agentPrompt(agentId: 'a-1'));
		$this->assertSame(expected: '', actual: (new ResearchObjects(objectService: $withoutPrompt))->agentPrompt(agentId: 'a-1'));
		$this->assertSame(expected: '', actual: (new ResearchObjects(objectService: $missing))->agentPrompt(agentId: 'a-1'));
	}//end testTheAgentPromptIsTrimmedOrEmpty()
}//end class

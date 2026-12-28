<?php

/**
 * Tests for SessionCopyReadBack.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair\Migration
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

namespace OCA\Hermiq\Tests\Unit\Repair\Migration;

use OCA\Hermiq\Repair\Migration\SessionCopyReadBack;
use OCA\Hermiq\Repair\Migration\SessionCopyReads;
use OCA\Hermiq\Repair\Migration\SessionCopyVerifier;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(SessionCopyReadBack::class)]
#[UsesClass(SessionCopyVerifier::class)]
#[UsesClass(SessionCopyReads::class)]
final class SessionCopyReadBackTest extends TestCase {

	/**
	 * A source or copy entity with a uuid and a body.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The body.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);

		return $entity;
	}//end entity()

	/**
	 * Run the read-back over three conversations: one good copy, one emptied, one missing.
	 *
	 * @param array<string, string> $stored Receives what is written to the app config, by key.
	 * @param IOutput               $output The repair output.
	 *
	 * @return int The number of differing copies.
	 */
	private function runOverThreeConversations(array &$stored, IOutput $output): int {
		$config = $this->createMock(IAppConfig::class);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$stored): bool {
				$stored[$key] = $value;
				return true;
			}
		);
		$readBack = new SessionCopyReadBack(appConfig: $config, logger: $this->createMock(LoggerInterface::class));

		return $readBack->run(reads: $this->readsOfThreeConversations(), output: $output);
	}//end runOverThreeConversations()

	/**
	 * Three source conversations, of which the first copy is good, the second emptied and the third missing.
	 *
	 * @return SessionCopyReads
	 */
	private function readsOfThreeConversations(): SessionCopyReads {
		$sources = [];
		foreach (['c-1' => 'One', 'c-2' => 'Two', 'c-3' => 'Three'] as $uuid => $title) {
			$sources[] = $this->entity($uuid, ['id' => $uuid, 'title' => $title]);
		}

		$copies = [
			'c-1' => $this->entity('c-1', ['id' => 'c-1', 'title' => 'One', 'triggerOrigin' => 'human']),
			'c-2' => $this->entity('c-2', ['id' => 'c-2', 'title' => '', 'triggerOrigin' => 'human']),
		];
		$reads = new SessionCopyReads(
			sourcesOf: static fn (string $schema): array => ($schema === 'conversation' ? $sources : []),
			copyOf: static fn (string $schema, string $uuid): ?ObjectEntity => ($copies[$uuid] ?? null),
		);

		return $reads->copiedIn(['conversation' => ['c-1', 'c-2', 'c-3']]);
	}//end readsOfThreeConversations()

	/**
	 * A missing copy and an emptied copy are counted, named and stored; a good one is not.
	 *
	 * @return void
	 */
	public function testDifferingAndMissingCopiesAreCountedAndStored(): void {
		$stored = [];
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning');

		$count = $this->runOverThreeConversations(stored: $stored, output: $output);

		$this->assertSame(2, $count);
		$this->assertSame(
			'{"agentsession\/c-2":["title"],"agentsession\/c-3":["*"]}',
			$stored['session_migration_verification']
		);
	}//end testDifferingAndMissingCopiesAreCountedAndStored()
}//end class

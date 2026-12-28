<?php

/**
 * Hermiq AssistantPromptLibrary: the failure paths of reading, disabling, seeding and recording.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Assistant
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

namespace OCA\Hermiq\Tests\Unit\Service\Assistant;

use OCA\Hermiq\Service\Assistant\AssistantPromptLibrary;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\Assistant\AssistantPromptLibrary::class)]
final class AssistantPromptLibraryCoverageTest extends TestCase {

	/**
	 * Mock ObjectService.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * Mock audit mapper.
	 *
	 * @var AuditTrailMapper&MockObject
	 */
	private AuditTrailMapper $audit;

	/**
	 * Mock logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objects = $this->createMock(ObjectService::class);
		$this->objects->method('setRegister')->willReturnSelf();
		$this->objects->method('setSchema')->willReturnSelf();
		$this->audit = $this->createMock(AuditTrailMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The library.
	 *
	 * @return AssistantPromptLibrary
	 */
	private function library(): AssistantPromptLibrary {
		return new AssistantPromptLibrary(objectService: $this->objects, auditTrailMapper: $this->audit, logger: $this->logger);
	}//end library()

	/**
	 * A prompt entity.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private static function prompt(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);
		return $entity;
	}//end prompt()

	/**
	 * An empty id creates a new prompt without looking one up.
	 *
	 * @return void
	 */
	public function testAnEmptyIdCreatesANewPrompt(): void {
		$this->objects->expects($this->never())->method('find');
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, $options): ObjectEntity {
				$this->assertNull($options->uuid);
				return self::prompt('new-1', $object);
			}
		);

		$result = $this->library()->upsert(id: '', payload: ['label' => 'Summarise', 'prompt' => 'Summarise this record.']);

		$this->assertSame('new-1', $result['id']);
		$this->assertSame('Summarise', $result['label']);
		$this->assertTrue($result['administered']);
	}//end testAnEmptyIdCreatesANewPrompt()

	/**
	 * find('') is null without a lookup; a lookup that throws is null too.
	 *
	 * @return void
	 */
	public function testFindIsNullForAnEmptyIdAndOnAFailedLookup(): void {
		$this->objects->expects($this->once())->method('find')->willThrowException(new RuntimeException('gone'));

		$this->assertNull($this->library()->find(id: ''));
		$this->assertNull($this->library()->find(id: 'p1'));
	}//end testFindIsNullForAnEmptyIdAndOnAFailedLookup()

	/**
	 * disableAll skips prompts already off, logs a failed save and still records the act.
	 *
	 * @return void
	 */
	public function testDisableAllSkipsDisabledPromptsAndSurvivesAFailedSave(): void {
		$this->objects->method('findAll')->willReturn(
			['junk', self::prompt('off', ['enabled' => false]), self::prompt('bad', ['enabled' => true]), self::prompt('ok', [])]
		);
		$saved  = [];
		$stored = [];
		$this->objects->method('saveObject')->willReturnCallback(
			function (array $object, $options) use (&$saved, &$stored): ObjectEntity {
				if ($options->uuid === 'bad') {
					throw new RuntimeException('locked');
				}

				$saved[]  = $options->uuid;
				$stored[] = $object;
				return self::prompt((string)$options->uuid, $object);
			}
		);
		$this->logger->expects($this->once())->method('warning')->with(
			'Hermiq could not disable an assistant prompt: locked',
			$this->callback(static fn (array $context): bool => $context['prompt'] === 'bad')
		);
		$this->audit->expects($this->once())->method('recordObjectEvent');

		$this->assertSame(1, $this->library()->disableAll(usageScope: null, actor: 'admin'));
		$this->assertSame(['ok'], $saved);
		// Switched off, and marked as an administrator's act.
		$this->assertFalse(condition: $stored[0]['enabled']);
		$this->assertTrue(condition: $stored[0]['administered']);
	}//end testDisableAllSkipsDisabledPromptsAndSurvivesAFailedSave()

	/**
	 * A failed disable-all record is logged, the count still returned.
	 *
	 * @return void
	 */
	public function testAFailedDisableAllRecordIsLogged(): void {
		$this->objects->method('findAll')->willReturn([]);
		$this->audit->method('recordObjectEvent')->willThrowException(new RuntimeException('audit down'));
		$this->logger->expects($this->once())->method('warning')->with('Hermiq could not record the assistant-prompt disable-all: audit down');

		$this->assertSame(0, $this->library()->disableAll(usageScope: 'zaak', actor: 'admin'));
	}//end testAFailedDisableAllRecordIsLogged()

	/**
	 * An unreadable library is empty and logged.
	 *
	 * @return void
	 */
	public function testAnUnreadableLibraryIsEmpty(): void {
		$this->objects->method('findAll')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->once())->method('warning')->with('Hermiq could not read the assistant prompt library: db down');

		$this->assertSame([], $this->library()->all());
	}//end testAnUnreadableLibraryIsEmpty()

	/**
	 * A shipped prompt without a label is not installed.
	 *
	 * @return void
	 */
	public function testSeedSkipsPromptsWithoutALabel(): void {
		$this->objects->method('findAll')->willReturn([]);
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			static fn (array $object): ObjectEntity => self::prompt('p1', $object)
		);

		$result = $this->library()->seed(appId: 'procest', prompts: [['prompt' => 'no label'], ['label' => 'Real', 'prompt' => 'x']]);

		$this->assertSame(['installed' => 1, 'skipped' => 0], $result);
	}//end testSeedSkipsPromptsWithoutALabel()
}//end class

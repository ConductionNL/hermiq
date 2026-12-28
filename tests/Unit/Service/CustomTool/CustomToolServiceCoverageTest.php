<?php

/**
 * CustomToolService: finding the enabled tool for the acting user, and the
 * reads that fail or have nothing to read.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/custom-tools/spec.md#requirement-a-custom-tool-validates-its-input-and-calls-only-through-the-flow-tool-or-integriq-req-custool-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\CustomTool;

use OCA\Hermiq\Service\CustomTool\CustomToolDefinition;
use OCA\Hermiq\Service\CustomTool\CustomToolService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\CustomTool\CustomToolService::class)]
#[UsesClass(\OCA\Hermiq\Mcp\CustomToolDescriptors::class)]
#[UsesClass(\OCA\Hermiq\Service\CustomTool\CustomToolDefinition::class)]
#[UsesClass(\OCA\Hermiq\Service\CustomTool\CustomToolTarget::class)]
final class CustomToolServiceCoverageTest extends TestCase {

	/**
	 * A stored tool.
	 *
	 * @param string               $uuid   Its uuid.
	 * @param array<string, mixed> $change Changes to the permit check.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(string $uuid, array $change=[]): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setVersion('1.0.2');
		$entity->setObject(array_replace(CustomToolDefinition::normalise(payload: CustomToolDefinitionTest::vergunningcheck()), $change));
		return $entity;
	}//end entity()

	/**
	 * The service over an object service whose read answers the rows or throws.
	 *
	 * @param list<mixed>|null     $rows   The rows; null makes the read throw.
	 * @param LoggerInterface|null $logger The logger.
	 *
	 * @return CustomToolService
	 */
	private function service(?array $rows, ?LoggerInterface $logger=null): CustomToolService {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		if ($rows === null) {
			$objects->method('findAll')->willThrowException(new RuntimeException('register offline'));
		} else {
			$objects->method('findAll')->willReturn($rows);
		}

		$objects->expects($this->never())->method('find');

		return new CustomToolService(objectService: $objects, logger: $logger ?? $this->createMock(LoggerInterface::class));
	}//end service()

	/**
	 * The enabled tool with the slug is found with its id and version; a disabled or other one is not.
	 *
	 * @return void
	 */
	public function testTheEnabledToolIsFoundBySlug(): void {
		$service = $this->service(rows: ['junk', self::entity(uuid: 'tool-0', change: ['slug' => 'oud', 'enabled' => false]), self::entity(uuid: 'tool-1')]);

		$found = $service->findEnabledForActingUser(slug: 'vergunningcheck');
		$this->assertSame('vergunningcheck', $found['slug']);
		$this->assertSame('1.0.2', $found['version']);
		$this->assertNull($service->findEnabledForActingUser(slug: 'oud'));
		$this->assertNull($service->findEnabledForActingUser(slug: 'onbekend'));
	}//end testTheEnabledToolIsFoundBySlug()

	/**
	 * A read that fails finds no tool and offers no descriptors, and is logged.
	 *
	 * @return void
	 */
	public function testAFailingReadIsLoggedAndOffersNothing(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(2))->method('warning')->with(
			$this->logicalOr(
				'Hermiq custom tool vergunningcheck could not be read: register offline',
				'Hermiq custom tools could not be read: register offline'
			)
		);
		$service = $this->service(rows: null, logger: $logger);

		$this->assertNull($service->findEnabledForActingUser(slug: 'vergunningcheck'));
		$this->assertSame([], $service->descriptors());
	}//end testAFailingReadIsLoggedAndOffersNothing()

	/**
	 * An empty uuid is never looked up.
	 *
	 * @return void
	 */
	public function testAnEmptyUuidFindsNothing(): void {
		$this->assertNull($this->service(rows: [])->findById(uuid: ''));
	}//end testAnEmptyUuidFindsNothing()
}//end class

<?php

/**
 * Hermiq Image and domain tool descriptors unit tests.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Mcp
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
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\DomainToolDescriptors;
use OCA\Hermiq\Mcp\ImageToolDescriptors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the image and domain MCP tool descriptors.
 */
class ImageDomainToolDescriptorsTest extends TestCase {

	/**
	 * The descriptor sets the tests check.
	 *
	 * @return array<string, array{0: array<int, string>, 1: array<int, array<string, mixed>>}>
	 */
	public static function descriptorSets(): array {
		return [
			'image'  => [ImageToolDescriptors::IDS, ImageToolDescriptors::ALL],
			'domain' => [DomainToolDescriptors::IDS, DomainToolDescriptors::ALL],
		];
	}//end descriptorSets()

	/**
	 * The id list names exactly the descriptors, in order, all under the app prefix.
	 *
	 * @param array<int, string>               $ids        The declared ids.
	 * @param array<int, array<string, mixed>> $descriptors The descriptors.
	 *
	 * @return void
	 */
	#[DataProvider('descriptorSets')]
	public function testIdsMatchTheDescriptors(array $ids, array $descriptors): void {
		$this->assertSame($ids, array_column($descriptors, 'id'));
		foreach ($ids as $id) {
			$this->assertStringStartsWith('hermiq.', $id);
		}
	}//end testIdsMatchTheDescriptors()

	/**
	 * Every descriptor carries the fields an MCP tool needs, with a schema that lists only declared required properties.
	 *
	 * @param array<int, string>               $ids        The declared ids.
	 * @param array<int, array<string, mixed>> $descriptors The descriptors.
	 *
	 * @return void
	 */
	#[DataProvider('descriptorSets')]
	public function testEveryDescriptorIsComplete(array $ids, array $descriptors): void {
		$this->assertCount(count($ids), array_unique($ids));
		foreach ($descriptors as $descriptor) {
			foreach (['id', 'subject', 'action', 'reach', 'name', 'description', 'inputSchema', 'readOnlyHint', 'destructiveHint', 'idempotentHint', 'scope'] as $key) {
				$this->assertArrayHasKey($key, $descriptor, $descriptor['id'] . ' lacks ' . $key);
			}

			$this->assertSame('object', $descriptor['inputSchema']['type']);
			foreach ($descriptor['inputSchema']['required'] as $required) {
				$this->assertArrayHasKey($required, $descriptor['inputSchema']['properties']);
			}
		}
	}//end testEveryDescriptorIsComplete()

	/**
	 * The domain tools only read: read-only, idempotent and not destructive.
	 *
	 * @return void
	 */
	public function testDomainToolsAreReadOnly(): void {
		foreach (DomainToolDescriptors::ALL as $descriptor) {
			$this->assertTrue($descriptor['readOnlyHint'], $descriptor['id']);
			$this->assertTrue($descriptor['idempotentHint'], $descriptor['id']);
			$this->assertFalse($descriptor['destructiveHint'], $descriptor['id']);
			$this->assertSame('read', $descriptor['scope']);
		}
	}//end testDomainToolsAreReadOnly()

	/**
	 * Creating an image writes a file, so the tool is not read-only, and it needs a prompt.
	 *
	 * @return void
	 */
	public function testGenerateImageWritesAndNeedsAPrompt(): void {
		$descriptor = ImageToolDescriptors::ALL[0];

		$this->assertSame(ImageToolDescriptors::GENERATE_IMAGE, $descriptor['id']);
		$this->assertFalse($descriptor['readOnlyHint']);
		$this->assertFalse($descriptor['destructiveHint']);
		$this->assertSame('create', $descriptor['scope']);
		$this->assertSame(['prompt'], $descriptor['inputSchema']['required']);
	}//end testGenerateImageWritesAndNeedsAPrompt()
}//end class

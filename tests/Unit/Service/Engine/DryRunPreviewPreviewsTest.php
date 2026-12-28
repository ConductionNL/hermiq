<?php

/**
 * Tests for DryRunPreview::previews().
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\DryRunPreview;
use OCA\Hermiq\Service\ToolClassificationService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\Engine\DryRunPreview::class)]
#[CoversClass(DryRunPreview::class)]
class DryRunPreviewPreviewsTest extends TestCase {
	/**
	 * Without a classifier every tool is previewed, never called.
	 *
	 * @return void
	 */
	public function testPreviewsEveryToolWithoutAClassifier(): void {
		$this->assertTrue((new DryRunPreview())->previews(toolId: 'x.read', descriptor: null));
	}//end testPreviewsEveryToolWithoutAClassifier()

	/**
	 * With a classifier only the side-effecting tools are previewed.
	 *
	 * @return void
	 */
	public function testPreviewsOnlySideEffectingToolsWithAClassifier(): void {
		$classifier = $this->createMock(ToolClassificationService::class);
		$classifier->method('isSideEffecting')->willReturnCallback(
			static fn (string $id, ?array $descriptor = null): bool => $id === 'x.write'
		);
		$preview = new DryRunPreview(classifier: $classifier);

		$this->assertTrue($preview->previews(toolId: 'x.write', descriptor: null));
		$this->assertFalse($preview->previews(toolId: 'x.read', descriptor: null));
	}//end testPreviewsOnlySideEffectingToolsWithAClassifier()
}//end class

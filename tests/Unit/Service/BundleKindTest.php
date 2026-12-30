<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BundleKind;
use PHPUnit\Framework\TestCase;

/**
 * A bundle kind names an entry kind, caps how many a bundle carries, and may load a declared entry.
 *
 * @covers \OCA\Hermiq\Service\BundleKind
 */
final class BundleKindTest extends TestCase {
	public function testAKindForWritingOnlyHasNoLoader(): void {
		$kind = new BundleKind('skill', 20);

		$this->assertSame('skill', $kind->name);
		$this->assertSame(20, $kind->cap);
		$this->assertNull($kind->load);
	}

	public function testTheLoaderIsCalledWithTheSafeNameOfTheEntry(): void {
		$kind = new BundleKind('agent', 5, static fn (string $safeName): array => ['loaded' => $safeName]);

		$this->assertNotNull($kind->load);
		$this->assertSame(['loaded' => 'reporter'], ($kind->load)('reporter'));
	}
}

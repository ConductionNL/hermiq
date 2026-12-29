<?php

/**
 * Hermiq FlowItemSlot unit tests.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Flow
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
 * @spec exclude Value helper, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Flow;

use OCA\Hermiq\Flow\FlowItemSlot;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for FlowItemSlot.
 */
class FlowItemSlotTest extends TestCase {

	/**
	 * The slot reads the json of its item and falls back to an empty list.
	 *
	 * @return void
	 */
	public function testJsonReadsTheItemJson(): void {
		$this->assertSame(['a' => 1], (new FlowItemSlot(['json' => ['a' => 1]], 0))->json());
		$this->assertSame([], (new FlowItemSlot([], 0))->json());
	}//end testJsonReadsTheItemJson()

	/**
	 * A replaced json keeps the binary parts and points back at the item it came from.
	 *
	 * @return void
	 */
	public function testWithJsonKeepsBinaryAndPairsTheItem(): void {
		$slot = new FlowItemSlot(['json' => ['a' => 1], 'binary' => ['file' => 'x']], 3);

		$this->assertSame(
			['json' => ['b' => 2], 'binary' => ['file' => 'x'], 'pairedItem' => ['item' => 3]],
			$slot->withJson(['b' => 2])
		);
	}//end testWithJsonKeepsBinaryAndPairsTheItem()

	/**
	 * Without binary parts the result carries an empty binary list, and a string index is paired as given.
	 *
	 * @return void
	 */
	public function testWithJsonDefaultsBinaryAndKeepsStringIndex(): void {
		$result = (new FlowItemSlot(['json' => []], 'k'))->withJson(['c' => 3]);

		$this->assertSame([], $result['binary']);
		$this->assertSame(['item' => 'k'], $result['pairedItem']);
	}//end testWithJsonDefaultsBinaryAndKeepsStringIndex()
}//end class

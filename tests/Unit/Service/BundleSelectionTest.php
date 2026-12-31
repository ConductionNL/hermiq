<?php

/**
 * Unit tests for BundleSelection.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BundleKind;
use OCA\Hermiq\Service\BundleSelection;
use PHPUnit\Framework\TestCase;

/**
 * Which items of one kind go into a bundle, and why the others are dropped.
 *
 * @covers \OCA\Hermiq\Service\BundleSelection
 * @uses   \OCA\Hermiq\Service\BundleKind
 */
final class BundleSelectionTest extends TestCase {

	/**
	 * The rejections reported, as [name, reason].
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private array $rejected = [];

	/**
	 * A selection of skills with the given cap that records its rejections.
	 *
	 * @param int $cap The most items the bundle takes.
	 *
	 * @return BundleSelection
	 */
	private function selection(int $cap): BundleSelection {
		return new BundleSelection(
			kind: new BundleKind(name: 'skill', cap: $cap),
			reject: function (string $name, string $reason): void {
				$this->rejected[] = [$name, $reason];
			}
		);
	}//end selection()

	/**
	 * Items with a valid, unused name are accepted under that name, with the item kept.
	 *
	 * @return void
	 */
	public function testItemsWithAValidNameAreAccepted(): void {
		$selection = $this->selection(cap: 5);

		$selection->offer(item: ['name' => 'Write Notes'], name: 'write-notes');
		$selection->offer(item: ['name' => 'Triage'], name: 'triage');

		$this->assertSame(
			expected: [
				['name' => 'write-notes', 'item' => ['name' => 'Write Notes']],
				['name' => 'triage', 'item' => ['name' => 'Triage']],
			],
			actual: $selection->accepted
		);
		$this->assertSame(expected: [], actual: $selection->dropped);
		$this->assertSame(expected: [], actual: $this->rejected);
	}//end testItemsWithAValidNameAreAccepted()

	/**
	 * An item without a valid name is dropped under its raw name and reported.
	 *
	 * @return void
	 */
	public function testAnInvalidNameIsDroppedAndReported(): void {
		$selection = $this->selection(cap: 5);

		$selection->offer(item: ['name' => '../etc'], name: null);
		$selection->offer(item: [], name: null);

		$this->assertSame(
			expected: [['name' => '../etc', 'reason' => 'invalid_name'], ['name' => '', 'reason' => 'invalid_name']],
			actual: $selection->dropped
		);
		$this->assertSame(expected: ['../etc', 'not a valid bundled skill name'], actual: $this->rejected[0]);
		$this->assertSame(expected: [], actual: $selection->accepted);
	}//end testAnInvalidNameIsDroppedAndReported()

	/**
	 * Once the cap is reached, further items are dropped under their safe name.
	 *
	 * @return void
	 */
	public function testItemsPastTheCapAreDropped(): void {
		$selection = $this->selection(cap: 1);

		$selection->offer(item: ['name' => 'One'], name: 'one');
		$selection->offer(item: ['name' => 'Two'], name: 'two');

		$this->assertSame(expected: ['one'], actual: array_column($selection->accepted, 'name'));
		$this->assertSame(expected: [['name' => 'two', 'reason' => 'cap_reached']], actual: $selection->dropped);
		$this->assertSame(expected: [['two', 'bundle skill cap of 1 reached']], actual: $this->rejected);
	}//end testItemsPastTheCapAreDropped()

	/**
	 * Two items whose names map onto the same path: the second is dropped, never overwriting the first.
	 *
	 * @return void
	 */
	public function testASecondItemOnTheSamePathIsDropped(): void {
		$selection = $this->selection(cap: 5);

		$selection->offer(item: ['name' => 'Write Notes'], name: 'write-notes');
		$selection->offer(item: ['name' => 'write_notes!'], name: 'write-notes');

		$this->assertSame(expected: [['name' => 'write-notes', 'item' => ['name' => 'Write Notes']]], actual: $selection->accepted);
		$this->assertSame(expected: [['name' => 'write_notes!', 'reason' => 'duplicate_directory_name']], actual: $selection->dropped);
		$this->assertSame(expected: [['write_notes!', 'skill path name "write-notes" already taken in this bundle']], actual: $this->rejected);
	}//end testASecondItemOnTheSamePathIsDropped()
}//end class

<?php

/**
 * Unit tests for RecipientNotice.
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
 *
 * @spec openspec/changes/archive/2026-09-06-talk-delivery/tasks.md#1-deliveryservice-core
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\RecipientNotice;
use PHPUnit\Framework\TestCase;

/**
 * Tests that the notice carries its two closures unchanged.
 *
 * @spec openspec/changes/archive/2026-09-06-talk-delivery/tasks.md#1-deliveryservice-core
 */
class RecipientNoticeTest extends TestCase {

	/**
	 * The notice exposes the closures it was built with and does not call them itself.
	 *
	 * @return void
	 */
	public function testHoldsClosuresWithoutCallingThem(): void {
		$calls = 0;
		$configure = static function ($notification) use (&$calls) {
			$calls++;
			return $notification;
		};
		$talkText = static function () use (&$calls): string {
			$calls++;
			return 'note to self';
		};

		$notice = new RecipientNotice($configure, $talkText);

		$this->assertSame(0, $calls);
		$this->assertSame($configure, $notice->configure);
		$this->assertSame($talkText, $notice->talkText);
		$this->assertSame('note to self', ($notice->talkText)());
		$this->assertSame(1, $calls);
	}//end testHoldsClosuresWithoutCallingThem()
}//end class

<?php

/**
 * Unit tests for ScheduleAlert.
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
use OCA\Hermiq\Service\ScheduleAlert;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the alert value object a schedule owner is notified with.
 *
 * @spec openspec/changes/archive/2026-09-06-talk-delivery/tasks.md#1-deliveryservice-core
 */
class ScheduleAlertTest extends TestCase {

	/**
	 * The alert keeps the log channel it was built with.
	 *
	 * @return void
	 */
	public function testKeepsTheLogChannel(): void {
		$alert = new ScheduleAlert(
			logChannel: 'dead_letter',
			notice: static fn (string $uuid, string $name): RecipientNotice => new RecipientNotice(
				configure: static fn (mixed $n): mixed => $n,
				talkText: static fn (): string => ''
			)
		);

		$this->assertSame(expected: 'dead_letter', actual: $alert->logChannel);
	}//end testKeepsTheLogChannel()

	/**
	 * The notice closure receives the schedule UUID and name, and its text carries the name.
	 *
	 * @return void
	 */
	public function testNoticeIsBuiltFromTheScheduleUuidAndName(): void {
		$seen  = [];
		$alert = new ScheduleAlert(
			logChannel: 'circuit_breaker',
			notice: static function (string $uuid, string $name) use (&$seen): RecipientNotice {
				$seen = [$uuid, $name];
				return new RecipientNotice(
					configure: static fn (mixed $n): mixed => $n,
					talkText: static fn (): string => sprintf('Schedule %s (%s) paused', $name, $uuid)
				);
			}
		);

		$notice = ($alert->notice)('uuid-1', 'Nightly report');

		$this->assertSame(expected: ['uuid-1', 'Nightly report'], actual: $seen);
		$this->assertInstanceOf(expected: RecipientNotice::class, actual: $notice);
		$this->assertSame(expected: 'Schedule Nightly report (uuid-1) paused', actual: ($notice->talkText)());
		$this->assertSame(expected: 'x', actual: ($notice->configure)('x'));
	}//end testNoticeIsBuiltFromTheScheduleUuidAndName()
}//end class

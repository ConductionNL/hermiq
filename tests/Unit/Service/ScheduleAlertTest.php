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

		$this->assertSame('dead_letter', $alert->logChannel);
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

		$this->assertSame(['uuid-1', 'Nightly report'], $seen);
		$this->assertInstanceOf(RecipientNotice::class, $notice);
		$this->assertSame('Schedule Nightly report (uuid-1) paused', ($notice->talkText)());
		$this->assertSame('x', ($notice->configure)('x'));
	}//end testNoticeIsBuiltFromTheScheduleUuidAndName()
}//end class

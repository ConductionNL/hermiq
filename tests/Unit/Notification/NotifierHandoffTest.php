<?php

/**
 * The `handoff_result` notification (flows-hand-off-and-wait).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Notification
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

namespace OCA\Hermiq\Tests\Unit\Notification;

use OCA\Hermiq\Notification\Notifier;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Notification\Notifier::class)]
final class NotifierHandoffTest extends TestCase {

	/**
	 * A finished handoff names the work and points to the conversation.
	 *
	 * @return void
	 */
	public function testAHandoffResultNamesTheWork(): void {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('imagePath')->willReturn('/img');
		$urls->method('getAbsoluteURL')->willReturn('https://x/img');

		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('hermiq');
		$notification->method('getSubject')->willReturn('handoff_result');
		$notification->method('getSubjectParameters')->willReturn(['name' => 'Vergunningcheck']);
		$notification->expects($this->once())->method('setParsedSubject')->with('Your assistant has the result of “Vergunningcheck”.')->willReturnSelf();
		$notification->expects($this->once())->method('setParsedMessage')->with('Open the conversation to read its answer.')->willReturnSelf();
		$notification->method('setIcon')->willReturnSelf();

		(new Notifier($factory, $urls))->prepare($notification, 'en');
	}//end testAHandoffResultNamesTheWork()
}//end class

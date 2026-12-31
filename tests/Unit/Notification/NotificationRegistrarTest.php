<?php

/**
 * NotificationRegistrar: Hermiq's notifier is registered.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Notification;

use OCA\Hermiq\Notification\NotificationRegistrar;
use OCA\Hermiq\Notification\Notifier;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The notification registrar.
 */
#[CoversClass(\OCA\Hermiq\Notification\NotificationRegistrar::class)]
final class NotificationRegistrarTest extends TestCase {

	/**
	 * Register hands the Notifier class to the context, once.
	 *
	 * @return void
	 */
	public function testItRegistersTheNotifier(): void {
		$context = $this->createMock(IRegistrationContext::class);
		$context->expects($this->once())->method('registerNotifierService')->with(Notifier::class);
		(new NotificationRegistrar())->register(context: $context);
	}//end testItRegistersTheNotifier()
}//end class

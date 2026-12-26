<?php

/**
 * The file, contacts, calendar-listing and outbound-mail tool routing.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Mcp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\CalendarTools;
use OCA\Hermiq\Mcp\NativeToolCall;
use OCA\Hermiq\Mcp\PimToolRouter;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\Contacts\IManager as IContactsManager;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\Mail\IMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PimToolRouter::class)]
#[UsesClass(CalendarTools::class)]
#[UsesClass(NativeToolCall::class)]
final class PimToolRouterTest extends TestCase {

	/**
	 * The router with every manager doubled.
	 *
	 * @return PimToolRouter
	 */
	private function router(): PimToolRouter {
		$calendars = $this->createMock(ICalendarManager::class);
		$calendars->method('getCalendarsForPrincipal')->willReturn([]);

		return new PimToolRouter(
			rootFolder: $this->createMock(IRootFolder::class),
			contactsManager: $this->createMock(IContactsManager::class),
			calendarManager: $calendars,
			mailer: $this->createMock(IMailer::class)
		);
	}//end router()

	/**
	 * A call for alice with the given arguments.
	 *
	 * @param array<string, mixed> $arguments The tool arguments.
	 *
	 * @return NativeToolCall
	 */
	private function call(array $arguments): NativeToolCall {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		return new NativeToolCall(user: $user, arguments: $arguments);
	}//end call()

	public function testTheCalendarListingDefaultsToAWeek(): void {
		$result = $this->router()->invoke(toolId: 'hermiq.listCalendarEvents', call: $this->call(arguments: []));

		self::assertSame(['windowDays' => 7, 'events' => []], $result);
	}//end testTheCalendarListingDefaultsToAWeek()

	public function testAToolThatIsNotOneOfTheseIsLeftToTheNextRouter(): void {
		self::assertNull($this->router()->invoke(toolId: 'hermiq.listNotes', call: $this->call(arguments: [])));
	}//end testAToolThatIsNotOneOfTheseIsLeftToTheNextRouter()
}//end class

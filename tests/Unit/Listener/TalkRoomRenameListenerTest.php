<?php

/**
 * Unit tests for TalkRoomRenameListener.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Listener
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
 * @spec openspec/specs/session-channel-continuity/spec.md#requirement-a-session-begun-in-talk-can-be-continued-on-the-chat-page-req-schan-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Listener;

use OCA\Hermiq\Listener\TalkRoomRenameListener;
use OCA\Hermiq\Service\Talk\TalkRoomBinding;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;

/**
 * A renamed Talk room renames its bound session; every other event is ignored.
 *
 * @covers \OCA\Hermiq\Listener\TalkRoomRenameListener
 *
 * @spec openspec/specs/session-channel-continuity/spec.md#requirement-a-session-begun-in-talk-can-be-continued-on-the-chat-page-req-schan-001
 */
final class TalkRoomRenameListenerTest extends TestCase {

	/**
	 * A room modification event that answers like Talk's, for these values.
	 *
	 * @param mixed $property The changed property.
	 * @param mixed $token    The room token.
	 * @param mixed $old      The old value.
	 * @param mixed $new      The new value.
	 *
	 * @return Event
	 */
	private function modified(mixed $property, mixed $token, mixed $old, mixed $new): Event {
		$room = new class($token) {
			public function __construct(private readonly mixed $token) {
			}

			public function getToken(): mixed {
				return $this->token;
			}
		};

		return new class($property, $room, $old, $new) extends Event {
			public function __construct(
				private readonly mixed $property,
				private readonly object $room,
				private readonly mixed $old,
				private readonly mixed $new,
			) {
				parent::__construct();
			}

			public function getProperty(): mixed {
				return $this->property;
			}

			public function getRoom(): object {
				return $this->room;
			}

			public function getOldValue(): mixed {
				return $this->old;
			}

			public function getNewValue(): mixed {
				return $this->new;
			}
		};
	}//end modified()

	/**
	 * A rename passes the room token and both names to the binding.
	 *
	 * @return void
	 */
	public function testARenameIsFollowedOntoTheBoundSession(): void {
		$binding = $this->createMock(TalkRoomBinding::class);
		$binding->expects($this->once())->method('followRoomRename')->with('abc123', 'Old name', 'New name');

		(new TalkRoomRenameListener($binding))->handle($this->modified('name', 'abc123', 'Old name', 'New name'));
	}

	/**
	 * Another changed property is ignored.
	 *
	 * @return void
	 */
	public function testAnotherPropertyIsIgnored(): void {
		$binding = $this->createMock(TalkRoomBinding::class);
		$binding->expects($this->never())->method('followRoomRename');

		(new TalkRoomRenameListener($binding))->handle($this->modified('description', 'abc123', 'a', 'b'));
	}

	/**
	 * A room without a usable token is ignored.
	 *
	 * @return void
	 */
	public function testARoomWithoutATokenIsIgnored(): void {
		$binding = $this->createMock(TalkRoomBinding::class);
		$binding->expects($this->never())->method('followRoomRename');
		$listener = new TalkRoomRenameListener($binding);

		$listener->handle($this->modified('name', '', 'a', 'b'));
		$listener->handle($this->modified('name', null, 'a', 'b'));
		$listener->handle($this->modified('name', 42, 'a', 'b'));
	}

	/**
	 * An event that has no property getter is ignored.
	 *
	 * @return void
	 */
	public function testAnEventWithoutTheTalkGettersIsIgnored(): void {
		$binding = $this->createMock(TalkRoomBinding::class);
		$binding->expects($this->never())->method('followRoomRename');

		(new TalkRoomRenameListener($binding))->handle(new Event());
	}

	/**
	 * Missing old or new values reach the binding as empty strings.
	 *
	 * @return void
	 */
	public function testNullValuesBecomeEmptyStrings(): void {
		$binding = $this->createMock(TalkRoomBinding::class);
		$binding->expects($this->once())->method('followRoomRename')->with('abc123', '', 'New name');

		(new TalkRoomRenameListener($binding))->handle($this->modified('name', 'abc123', null, 'New name'));
	}
}

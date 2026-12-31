<?php

/**
 * A Talk invocation carries the turn of one chat message through the listener's steps.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Listener;

use OCA\Hermiq\Listener\TalkInvocation;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The room token, the message id in its three shapes, and the defaults a step fills in.
 */
#[CoversClass(\OCA\Hermiq\Listener\TalkInvocation::class)]
class TalkInvocationTest extends TestCase {

	/**
	 * Build an invocation for a payload.
	 *
	 * @param array<string, mixed> $payload The Talk event payload
	 * @param array<string, mixed> $turn    The turn the listener resolved
	 *
	 * @return TalkInvocation
	 */
	private function invocation(array $payload, array $turn=['roomToken' => 'abc123']): TalkInvocation {
		return new TalkInvocation(new Event(), $payload, $turn);
	}//end invocation()

	/**
	 * The room token is the one of the turn.
	 *
	 * @return void
	 */
	public function testRoomTokenIsTheTokenOfTheTurn(): void {
		$this->assertSame('room-9', $this->invocation([], ['roomToken' => 'room-9'])->roomToken());
	}//end testRoomTokenIsTheTokenOfTheTurn()

	/**
	 * A string message id is returned as it is.
	 *
	 * @return void
	 */
	public function testMessageIdOfAStringIsReturned(): void {
		$this->assertSame('42', $this->invocation(['object' => ['id' => '42']])->messageId());
	}//end testMessageIdOfAStringIsReturned()

	/**
	 * An integer message id is returned as text.
	 *
	 * @return void
	 */
	public function testMessageIdOfAnIntegerIsReturnedAsText(): void {
		$this->assertSame('7', $this->invocation(['object' => ['id' => 7]])->messageId());
	}//end testMessageIdOfAnIntegerIsReturnedAsText()

	/**
	 * A missing id or an id of another type reads as an empty message id.
	 *
	 * @return void
	 */
	public function testMessageIdIsEmptyWhenTheIdIsMissingOrNotScalarText(): void {
		$this->assertSame('', $this->invocation([])->messageId());
		$this->assertSame('', $this->invocation(['object' => []])->messageId());
		$this->assertSame('', $this->invocation(['object' => ['id' => ['x']]])->messageId());
		$this->assertSame('', $this->invocation(['object' => ['id' => 1.5]])->messageId());
	}//end testMessageIdIsEmptyWhenTheIdIsMissingOrNotScalarText()

	/**
	 * The steps start with no agent and no conversation, and keep the event and payload they were given.
	 *
	 * @return void
	 */
	public function testStartsWithoutAnAgentOrConversation(): void {
		$event = new Event();
		$invocation = new TalkInvocation($event, ['object' => ['id' => 1]], ['roomToken' => 't']);

		$this->assertSame('', $invocation->agentId);
		$this->assertNull($invocation->conversation);
		$this->assertSame($event, $invocation->event);
		$this->assertSame(['object' => ['id' => 1]], $invocation->payload);
	}//end testStartsWithoutAnAgentOrConversation()
}//end class

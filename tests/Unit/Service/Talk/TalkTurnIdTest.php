<?php

/**
 * Unit tests for TalkTurnId.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Talk
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/instant-talk/spec.md#requirement-turns-execute-immediately-with-claim-based-exactly-once-semantics
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use OCA\Hermiq\Service\Talk\TalkTurnId;
use PHPUnit\Framework\TestCase;

/**
 * Tests the deterministic turn id that keeps a redelivered event from answering twice.
 *
 * @spec openspec/specs/instant-talk/spec.md#requirement-turns-execute-immediately-with-claim-based-exactly-once-semantics
 */
class TalkTurnIdTest extends TestCase {

	/**
	 * The same room, message and agent give the same id, so a redelivery claims the same turn.
	 *
	 * @return void
	 */
	public function testTheSameInputsGiveTheSameId(): void {
		$first = TalkTurnId::derive(roomToken: 'room1', messageId: '42', agentId: 'agent-a');
		$second = TalkTurnId::derive(roomToken: 'room1', messageId: '42', agentId: 'agent-a');

		$this->assertSame(expected: $first, actual: $second);
		$this->assertSame(expected: hash('sha256', "room1\n42\nagent-a"), actual: $first);
		$this->assertSame(expected: 64, actual: strlen($first));
	}//end testTheSameInputsGiveTheSameId()

	/**
	 * Two agents addressed by one message each get their own turn id.
	 *
	 * @return void
	 */
	public function testEachAddressedAgentGetsItsOwnId(): void {
		$this->assertNotSame(
			expected: TalkTurnId::derive(roomToken: 'room1', messageId: '42', agentId: 'agent-a'),
			actual: TalkTurnId::derive(roomToken: 'room1', messageId: '42', agentId: 'agent-b')
		);
	}//end testEachAddressedAgentGetsItsOwnId()

	/**
	 * A different room or message gives a different id, and moving a character between fields does not collide.
	 *
	 * @return void
	 */
	public function testADifferentRoomOrMessageGivesADifferentId(): void {
		$base = TalkTurnId::derive(roomToken: 'room1', messageId: '42', agentId: 'agent-a');

		$this->assertNotSame(expected: $base, actual: TalkTurnId::derive(roomToken: 'room2', messageId: '42', agentId: 'agent-a'));
		$this->assertNotSame(expected: $base, actual: TalkTurnId::derive(roomToken: 'room1', messageId: '43', agentId: 'agent-a'));
		$this->assertNotSame(
			expected: TalkTurnId::derive(roomToken: 'ab', messageId: 'c', agentId: 'd'),
			actual: TalkTurnId::derive(roomToken: 'a', messageId: 'bc', agentId: 'd')
		);
	}//end testADifferentRoomOrMessageGivesADifferentId()

	/**
	 * A turn without a room token or message id has no id, so the executors run it unclaimed.
	 *
	 * @return void
	 */
	public function testAnUnknownRoomOrMessageGivesNoId(): void {
		$this->assertSame(expected: '', actual: TalkTurnId::derive(roomToken: '', messageId: '42', agentId: 'agent-a'));
		$this->assertSame(expected: '', actual: TalkTurnId::derive(roomToken: 'room1', messageId: '', agentId: 'agent-a'));
	}//end testAnUnknownRoomOrMessageGivesNoId()
}//end class

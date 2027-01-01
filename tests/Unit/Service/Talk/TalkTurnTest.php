<?php

/**
 * TalkTurn unit tests
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Talk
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

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use OCA\Hermiq\Service\Talk\TalkTurn;
use PHPUnit\Framework\TestCase;

/**
 * A Talk turn names its conversation and speaker and starts with nothing else filled in.
 *
 * @covers \OCA\Hermiq\Service\Talk\TalkTurn
 */
class TalkTurnTest extends TestCase {

	/**
	 * A new turn keeps its conversation and speaker and has an empty message, room, agent, chain and ids.
	 *
	 * @return void
	 */
	public function testANewTurnStartsWithOnlyItsConversationAndSpeaker(): void {
		$turn = new TalkTurn(conversationUuid: 'conv-1', speakerUid: 'alice');

		$this->assertSame('conv-1', $turn->conversationUuid);
		$this->assertSame('alice', $turn->speakerUid);
		$this->assertSame('', $turn->message);
		$this->assertSame('', $turn->roomToken);
		$this->assertSame('', $turn->agentId);
		$this->assertSame([], $turn->chain);
		$this->assertSame('', $turn->turnId);
		$this->assertSame('', $turn->messageId);
	}//end testANewTurnStartsWithOnlyItsConversationAndSpeaker()

	/**
	 * What is set on a turn is read back, and two turns do not share state.
	 *
	 * @return void
	 */
	public function testEachTurnKeepsItsOwnValues(): void {
		$turn = new TalkTurn(conversationUuid: 'conv-1', speakerUid: 'alice');
		$turn->message   = 'hello';
		$turn->roomToken = 'room9';
		$turn->agentId   = 'agent-2';
		$turn->chain     = ['agent-1', 'agent-2'];
		$turn->turnId    = 't-1';
		$turn->messageId = 'm-1';

		$other = new TalkTurn(conversationUuid: 'conv-2', speakerUid: 'bob');

		$this->assertSame(['hello', 'room9', 'agent-2', 't-1', 'm-1'], [$turn->message, $turn->roomToken, $turn->agentId, $turn->turnId, $turn->messageId]);
		$this->assertSame(['agent-1', 'agent-2'], $turn->chain);
		$this->assertSame('', $other->message);
		$this->assertSame([], $other->chain);
		$this->assertSame('bob', $other->speakerUid);
	}//end testEachTurnKeepsItsOwnValues()
}//end class

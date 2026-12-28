<?php

/**
 * TalkAgentChain's guards: a turn with nothing to follow is inert, and a failing follow never throws.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use OCA\Hermiq\Service\Talk\TalkAgentChain;
use OCA\Hermiq\Service\Talk\TalkChainBudget;
use OCA\Hermiq\Service\Talk\TalkChainMentions;
use OCA\Hermiq\Service\Talk\TalkChainRoom;
use OCA\Hermiq\Service\Talk\TalkTurn;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Following an answer fails soft.
 */
#[CoversClass(\OCA\Hermiq\Service\Talk\TalkAgentChain::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\TalkTurn::class)]
final class TalkAgentChainGuardTest extends TestCase {

	/**
	 * A turn in room-1 for the given agent.
	 *
	 * @param string $agentId The agent.
	 *
	 * @return TalkTurn
	 */
	private function turn(string $agentId): TalkTurn {
		$turn = new TalkTurn(conversationUuid: 'c1', speakerUid: 'bob');
		$turn->roomToken = 'room-1';
		$turn->agentId = $agentId;
		return $turn;
	}//end turn()

	/**
	 * A turn without an agent, or an empty answer, follows nothing.
	 *
	 * @return void
	 */
	public function testNothingToFollowIsInert(): void {
		$mentions = $this->createMock(originalClassName: TalkChainMentions::class);
		$mentions->expects($this->never())->method('mentionedAgents');
		$chain = new TalkAgentChain(
			$mentions,
			$this->createMock(originalClassName: TalkChainRoom::class),
			$this->createMock(originalClassName: TalkChainBudget::class),
			$this->createMock(originalClassName: LoggerInterface::class)
		);

		$this->assertSame(0, $chain->follow(turn: $this->turn(agentId: ''), answer: 'hi @x', messageId: '1'));
		$this->assertSame(0, $chain->follow(turn: $this->turn(agentId: 'a1'), answer: '  ', messageId: '1'));
	}//end testNothingToFollowIsInert()

	/**
	 * A failure while following is logged with the room and reads as zero turns taken.
	 *
	 * @return void
	 */
	public function testAFailingFollowIsLoggedAndTakesNoTurn(): void {
		$mentions = $this->createMock(originalClassName: TalkChainMentions::class);
		$mentions->method('mentionedAgents')->willThrowException(new RuntimeException('binding store down'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->anything(),
			$this->callback(static fn (array $c): bool => $c['roomToken'] === 'room-1' && $c['error'] === 'binding store down')
		);
		$chain = new TalkAgentChain(
			$mentions,
			$this->createMock(originalClassName: TalkChainRoom::class),
			$this->createMock(originalClassName: TalkChainBudget::class),
			$logger
		);

		$this->assertSame(0, $chain->follow(turn: $this->turn(agentId: 'a1'), answer: 'ask @bob', messageId: '1'));
	}//end testAFailingFollowIsLoggedAndTakesNoTurn()
}//end class

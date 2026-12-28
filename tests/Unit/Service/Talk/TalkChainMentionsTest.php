<?php

/**
 * Hermiq TalkChainMentionsTest.
 *
 * An agent's answer chains to the other agents of the room it names, never to the agent that wrote it.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use OCA\Hermiq\Kernel\Contracts\TalkAgentBindingInterface;
use OCA\Hermiq\Kernel\Contracts\TalkMentionMatcherInterface;
use OCA\Hermiq\Service\Talk\TalkChainMentions;
use OCA\Hermiq\Service\Talk\TalkTurn;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\Talk\TalkChainMentions
 */
final class TalkChainMentionsTest extends TestCase {

	/**
	 * Build the service over a room with the given agents (id => name) and a matcher that finds a name in the answer.
	 *
	 * @param array<string, string> $room The agents bound to the room.
	 *
	 * @return TalkChainMentions
	 */
	private function chain(array $room): TalkChainMentions {
		$binding = $this->createMock(originalClassName: TalkAgentBindingInterface::class);
		$binding->method('agentsForRoom')->willReturn(array_keys($room));
		$binding->method('agentName')->willReturnCallback(static fn (string $agentId): string => ($room[$agentId] ?? ''));

		$matcher = $this->createMock(originalClassName: TalkMentionMatcherInterface::class);
		$matcher->method('matchesAny')->willReturnCallback(
			static fn (string $content, array $names): bool => str_contains($content, '@' . $names[0])
		);

		return new TalkChainMentions(agentBinding: $binding, mentionMatcher: $matcher);
	}//end chain()

	/**
	 * Build a turn of the given agent in a room.
	 *
	 * @param string $agentId The agent whose turn it is.
	 *
	 * @return TalkTurn
	 */
	private function turn(string $agentId): TalkTurn {
		$turn            = new TalkTurn('conversation-1', 'alice');
		$turn->roomToken = 'room-1';
		$turn->agentId   = $agentId;

		return $turn;
	}//end turn()

	public function testAnAnswerThatMentionsAnotherAgentChainsToIt(): void {
		$chain = $this->chain(['a1' => 'Writer', 'a2' => 'Reviewer']);

		$this->assertSame(['a2'], $chain->mentionedAgents($this->turn('a1'), 'Over to @Reviewer.'));
	}//end testAnAnswerThatMentionsAnotherAgentChainsToIt()

	public function testAnAgentNeverChainsToItself(): void {
		$chain = $this->chain(['a1' => 'Writer', 'a2' => 'Reviewer']);

		$this->assertSame([], $chain->mentionedAgents($this->turn('a1'), 'I, @Writer, am done.'));
	}//end testAnAgentNeverChainsToItself()

	public function testAnAgentWithoutANameIsNeverMentioned(): void {
		$chain = $this->chain(['a1' => 'Writer', 'a2' => '']);

		$this->assertSame([], $chain->mentionedAgents($this->turn('a1'), 'Hello @'));
	}//end testAnAgentWithoutANameIsNeverMentioned()

	public function testSeveralMentionedAgentsKeepTheRoomOrder(): void {
		$chain = $this->chain(['a1' => 'Writer', 'a2' => 'Reviewer', 'a3' => 'Editor']);

		$this->assertSame(['a2', 'a3'], $chain->mentionedAgents($this->turn('a1'), '@Editor and @Reviewer, please.'));
	}//end testSeveralMentionedAgentsKeepTheRoomOrder()

	public function testAnAnswerWithoutMentionsChainsToNobody(): void {
		$chain = $this->chain(['a1' => 'Writer', 'a2' => 'Reviewer']);

		$this->assertSame([], $chain->mentionedAgents($this->turn('a1'), 'Done.'));
	}//end testAnAnswerWithoutMentionsChainsToNobody()
}//end class

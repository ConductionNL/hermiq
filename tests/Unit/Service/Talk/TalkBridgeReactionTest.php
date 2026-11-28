<?php

/**
 * TalkBridge's reaction removal and the legacy per-agent actor id.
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
 * @spec openspec/changes/instant-talk/specs/instant-talk/spec.md#requirement-acknowledgement-is-immediate-and-resolves-with-the-answer
 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-each-talk-enabled-agent-has-its-own-talk-bot-identity
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use OCA\Hermiq\Service\Talk\TalkBridge;
use OCA\Talk\Chat\ReactionManager;
use OCP\Talk\IBroker;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The ⏳ is removed with the arguments spreed takes, as the bot that put it there.
 */
final class TalkBridgeReactionTest extends TestCase {

	/**
	 * The reaction manager stub the bridge removes reactions through.
	 *
	 * @var ReactionManager
	 */
	private ReactionManager $reactions;

	/**
	 * The bridge over a room lookup and the reaction manager stub.
	 *
	 * @return TalkBridge
	 */
	private function bridge(): TalkBridge {
		$broker = $this->createMock(originalClassName: IBroker::class);
		$broker->method('hasBackend')->willReturn(true);
		$this->reactions = new ReactionManager();
		$rooms = new class {
			/**
			 * The room for a token.
			 *
			 * @param string $token The token.
			 *
			 * @return object
			 */
			public function getRoomByToken(string $token): object {
				return new \stdClass();
			}
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($rooms): object {
				if ($id === ReactionManager::class) {
					return $this->reactions;
				}

				return $rooms;
			}
		);

		return new TalkBridge(talkBroker: $broker, container: $container, logger: $this->createMock(originalClassName: LoggerInterface::class));
	}//end bridge()

	/**
	 * The reaction is removed for the agent's bot, with a display name before the
	 * message id as spreed's deleteReactionMessage() takes them.
	 *
	 * @return void
	 */
	public function testTheAcknowledgementIsRemovedWithSpreedsArguments(): void {
		$bridge = $this->bridge();

		self::assertTrue(condition: $bridge->removeReaction(roomToken: 'room-1', messageId: '28', reaction: '⏳', agentId: 'agent-1'));
		self::assertTrue(condition: $bridge->removeReaction(roomToken: 'room-1', messageId: '29', reaction: '⏳'));

		self::assertSame(
			expected: [
				['bots', 'bot-' . sha1('nextcloudapp://hermiq/agent-1'), TalkBridge::BOT_NAME, 28, '⏳'],
				['bots', 'bot-' . sha1(TalkBridge::BOT_URL), TalkBridge::BOT_NAME, 29, '⏳'],
			],
			actual: $this->reactions->deleted
		);
	}//end testTheAcknowledgementIsRemovedWithSpreedsArguments()

	/**
	 * A message id that is not a number, or no room, removes nothing.
	 *
	 * @return void
	 */
	public function testAGuardedRemovalTouchesNothing(): void {
		$bridge = $this->bridge();

		self::assertFalse(condition: $bridge->removeReaction(roomToken: '', messageId: '28', reaction: '⏳'));
		self::assertFalse(condition: $bridge->removeReaction(roomToken: 'room-1', messageId: 'x', reaction: '⏳'));
		self::assertSame(expected: [], actual: $this->reactions->deleted);
	}//end testAGuardedRemovalTouchesNothing()

	/**
	 * The legacy actor id is the hash of the legacy URL; no agent, no id.
	 *
	 * @return void
	 */
	public function testTheLegacyActorIdHashesTheLegacyUrl(): void {
		$bridge = $this->bridge();

		self::assertSame(expected: 'bot-' . sha1(string: 'nextcloudapp://hermiq-agent-1'), actual: $bridge->legacyBotActorId(agentId: 'agent-1'));
		self::assertNotSame(expected: $bridge->botActorId(agentId: 'agent-1'), actual: $bridge->legacyBotActorId(agentId: 'agent-1'));
		self::assertSame(expected: '', actual: $bridge->legacyBotActorId(agentId: '  '));
	}//end testTheLegacyActorIdHashesTheLegacyUrl()
}//end class

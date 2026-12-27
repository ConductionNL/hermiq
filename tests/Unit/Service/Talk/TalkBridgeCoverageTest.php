<?php

/**
 * TalkBridge's message editing, reaction removal failures, room names and bot membership.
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
 * @spec openspec/specs/instant-talk/spec.md#requirement-replies-stream-progressively-where-talk-supports-message-editing
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use DateTime;
use OCA\Hermiq\Service\Talk\TalkBridge;
use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\ReactionManager;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCP\Talk\IBroker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Guarded Talk calls: true on success, false or null (never an exception) on failure.
 */
#[CoversClass(\OCA\Hermiq\Service\Talk\TalkBridge::class)]
final class TalkBridgeCoverageTest extends TestCase {

	/**
	 * A bridge whose container resolves the given services.
	 *
	 * @param array<string, object> $services Services by id; anything else throws.
	 * @param bool                  $backend  Whether Talk's broker reports a backend.
	 * @param LoggerInterface|null  $logger   An optional logger mock.
	 *
	 * @return TalkBridge
	 */
	private function bridge(array $services, bool $backend = true, ?LoggerInterface $logger = null): TalkBridge {
		$broker = $this->createMock(originalClassName: IBroker::class);
		$broker->method('hasBackend')->willReturn($backend);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($services): object {
				if (isset($services[$id]) === true) {
					return $services[$id];
				}

				throw new RuntimeException('no service ' . $id);
			}
		);

		return new TalkBridge(
			talkBroker: $broker,
			container: $container,
			logger: ($logger ?? $this->createMock(originalClassName: LoggerInterface::class))
		);
	}//end bridge()

	/**
	 * A room manager returning the given room, or throwing when null.
	 *
	 * @param object|null $room The room.
	 *
	 * @return object
	 */
	private function rooms(?object $room): object {
		return new class($room) {
			/**
			 * Constructor.
			 *
			 * @param object|null $room The room.
			 */
			public function __construct(private readonly ?object $room) {
			}

			/**
			 * The room for a token.
			 *
			 * @param string $token The token.
			 *
			 * @return object
			 */
			public function getRoomByToken(string $token): object {
				if ($this->room === null) {
					throw new RuntimeException('room gone');
				}

				return $this->room;
			}
		};
	}//end rooms()

	/**
	 * Editing is supported when Talk is present and the chat manager can edit.
	 *
	 * @return void
	 */
	public function testSupportsEditingFollowsAvailability(): void {
		$this->assertTrue($this->bridge(services: [])->supportsEditing());
		$this->assertFalse($this->bridge(services: [], backend: false)->supportsEditing());
	}//end testSupportsEditingFollowsAvailability()

	/**
	 * An edit runs as the agent's bot participant with the new text.
	 *
	 * @return void
	 */
	public function testEditMessageEditsAsTheBot(): void {
		$room = new Room();
		$comment = new \stdClass();
		$chat = $this->createMock(originalClassName: ChatManager::class);
		$chat->expects($this->once())->method('getComment')->with($room, '42')->willReturn($comment);
		$chat->expects($this->once())->method('editMessage')->with(
			$room,
			$comment,
			$this->callback(static fn ($p): bool => $p instanceof Participant),
			$this->isInstanceOf(DateTime::class),
			'new text'
		)->willReturn($comment);
		$bridge = $this->bridge(services: ['OCA\\Talk\\Manager' => $this->rooms(room: $room), 'OCA\\Talk\\Chat\\ChatManager' => $chat]);

		$this->assertTrue($bridge->editMessage(roomToken: 'tok', messageId: '42', newText: 'new text', agentId: 'a1'));
	}//end testEditMessageEditsAsTheBot()

	/**
	 * Empty inputs and an unavailable Talk refuse without calling spreed.
	 *
	 * @return void
	 */
	public function testEditMessageRefusesEmptyInput(): void {
		$bridge = $this->bridge(services: []);
		$this->assertFalse($bridge->editMessage(roomToken: '', messageId: '1', newText: 'x'));
		$this->assertFalse($bridge->editMessage(roomToken: 't', messageId: '', newText: 'x'));
		$this->assertFalse($bridge->editMessage(roomToken: 't', messageId: '1', newText: '  '));
		$this->assertFalse($this->bridge(services: [], backend: false)->editMessage(roomToken: 't', messageId: '1', newText: 'x'));
	}//end testEditMessageRefusesEmptyInput()

	/**
	 * A failing edit is logged and reads as false.
	 *
	 * @return void
	 */
	public function testEditMessageFailureReturnsFalse(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('info');
		$bridge = $this->bridge(services: ['OCA\\Talk\\Manager' => $this->rooms(room: null)], logger: $logger);

		$this->assertFalse($bridge->editMessage(roomToken: 'tok', messageId: '42', newText: 'x'));
	}//end testEditMessageFailureReturnsFalse()

	/**
	 * Reaction removal refuses without Talk and swallows a failing spreed call.
	 *
	 * @return void
	 */
	public function testRemoveReactionGuards(): void {
		$this->assertFalse(
			$this->bridge(services: [], backend: false)->removeReaction(roomToken: 't', messageId: '1', reaction: 'x')
		);

		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('debug');
		$reactions = $this->createMock(originalClassName: ReactionManager::class);
		$reactions->method('deleteReactionMessage')->willThrowException(new RuntimeException('nope'));
		$bridge = $this->bridge(
			services: ['OCA\\Talk\\Manager' => $this->rooms(room: new Room()), ReactionManager::class => $reactions],
			logger: $logger
		);

		$this->assertFalse($bridge->removeReaction(roomToken: 't', messageId: '7', reaction: 'x'));
	}//end testRemoveReactionGuards()

	/**
	 * The room name is trimmed; blank, unreadable or Talk-less reads as null.
	 *
	 * @return void
	 */
	public function testRoomName(): void {
		$named = new class {
			/**
			 * The name.
			 *
			 * @return string
			 */
			public function getName(): string {
				return '  Team room ';
			}
		};
		$blank = new class {
			/**
			 * The name.
			 *
			 * @return string
			 */
			public function getName(): string {
				return ' ';
			}
		};

		$this->assertSame('Team room', $this->bridge(services: ['OCA\\Talk\\Manager' => $this->rooms(room: $named)])->roomName(roomToken: 't'));
		$this->assertNull($this->bridge(services: ['OCA\\Talk\\Manager' => $this->rooms(room: $blank)])->roomName(roomToken: 't'));
		$this->assertNull($this->bridge(services: ['OCA\\Talk\\Manager' => $this->rooms(room: null)])->roomName(roomToken: 't'));
		$this->assertNull($this->bridge(services: [])->roomName(roomToken: ''));
		$this->assertNull($this->bridge(services: [], backend: false)->roomName(roomToken: 't'));
	}//end testRoomName()

	/**
	 * Bot membership matches the agent's bot url; errors and guards fail closed.
	 *
	 * @return void
	 */
	public function testIsAgentBotIn(): void {
		$bot = static function (string $url): object {
			return new class($url) {
				/**
				 * Constructor.
				 *
				 * @param string $url The bot url.
				 */
				public function __construct(private readonly string $url) {
				}

				/**
				 * The bot server.
				 *
				 * @return object
				 */
				public function getBotServer(): object {
					$url = $this->url;
					return new class($url) {
						/**
						 * Constructor.
						 *
						 * @param string $url The url.
						 */
						public function __construct(private readonly string $url) {
						}

						/**
						 * The url.
						 *
						 * @return string
						 */
						public function getUrl(): string {
							return $this->url;
						}
					};
				}
			};
		};
		$bots = new class([$bot('other'), $bot(TalkBridge::botUrlFor(agentId: 'a1'))]) {
			/**
			 * Constructor.
			 *
			 * @param object[] $bots The bots.
			 */
			public function __construct(private readonly array $bots) {
			}

			/**
			 * The bots of a room.
			 *
			 * @param string $token The token.
			 *
			 * @return object[]
			 */
			public function getBotsForToken(string $token): array {
				return $this->bots;
			}
		};
		$bridge = $this->bridge(services: ['OCA\\Talk\\Service\\BotService' => $bots]);

		$this->assertTrue($bridge->isAgentBotIn(roomToken: 't', agentId: 'a1'));
		$this->assertFalse($bridge->isAgentBotIn(roomToken: 't', agentId: 'a2'));
		$this->assertFalse($bridge->isAgentBotIn(roomToken: 't', agentId: ' '));
		$this->assertFalse($this->bridge(services: [], backend: false)->isAgentBotIn(roomToken: 't', agentId: 'a1'));

		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('debug');
		$this->assertFalse($this->bridge(services: [], logger: $logger)->isAgentBotIn(roomToken: 't', agentId: 'a1'));
	}//end testIsAgentBotIn()
}//end class

<?php

/**
 * TalkTurnService: streamed tokens reach the progressive reply, an undelivered answer is
 * not reported as posted, and the acknowledgement is resolved as the answering agent's bot first.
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
 * @spec openspec/specs/instant-talk/spec.md#requirement-acknowledgement-is-immediate-and-resolves-with-the-answer
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use OCA\Hermiq\Service\Engine\Engine;
use OCA\Hermiq\Service\Engine\StreamYieldChannel;
use OCA\Hermiq\Service\Talk\TalkBridge;
use OCA\Hermiq\Service\Talk\TalkRoomBinding;
use OCA\Hermiq\Service\Talk\TalkTurn;
use OCA\Hermiq\Service\Talk\TalkTurnCollaborators;
use OCA\Hermiq\Service\Talk\TalkTurnOptions;
use OCA\Hermiq\Service\Talk\TalkTurnService;
use OCA\Hermiq\Tests\Support\EngineTurnArgs;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Streaming, delivery and acknowledgement edges of one Talk turn.
 */
#[CoversClass(\OCA\Hermiq\Service\Talk\TalkTurnService::class)]
#[CoversClass(\OCA\Hermiq\Service\Talk\TalkProgressiveReply::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\TalkTurn::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\TalkTurnCollaborators::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\TalkTurnOptions::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\TalkReplyTarget::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\StreamYieldChannel::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\EngineTurnRequest::class)]
final class TalkTurnServiceCoverageTest extends TestCase {

	/**
	 * The removeReaction calls, as [agentId|null].
	 *
	 * @var array<int, string|null>
	 */
	private array $removals = [];

	/**
	 * The service over doubles.
	 *
	 * @param bool $posted        What postToRoom answers.
	 * @param bool $agentRemoves  Whether removing the agent bot's reaction succeeds.
	 * @param int  $throttle      The configured edit throttle.
	 *
	 * @return TalkTurnService
	 */
	private function service(bool $posted, bool $agentRemoves, int $throttle = 3): TalkTurnService {
		$speaker = $this->createMock(originalClassName: IUser::class);
		$speaker->method('getUID')->willReturn('alice');
		$users = $this->createMock(originalClassName: IUserManager::class);
		$users->method('get')->willReturn($speaker);

		$engine = $this->createMock(originalClassName: Engine::class);
		$engine->method('processMessage')->willReturnCallback(EngineTurnArgs::spread(
			static function (...$args): array {
				$channel = current(array_filter($args, static fn ($a): bool => $a instanceof StreamYieldChannel));
				$channel->emitToken('Hel');
				$channel->emitToken('lo');
				return ['message' => 'Hello'];
			}
		));

		$bridge = $this->createMock(originalClassName: TalkBridge::class);
		$bridge->method('supportsEditing')->willReturn(true);
		// The early post does not land, so the reply falls back to one whole message.
		$bridge->expects($this->once())->method('postToRoomReturningId')->willReturn(null);
		$bridge->expects($this->never())->method('editMessage');
		$bridge->expects($this->once())->method('postToRoom')->with('room-1', 'Hello', 'agent-9')->willReturn($posted);
		$bridge->method('removeReaction')->willReturnCallback(
			function (string $roomToken, string $messageId, string $reaction, ?string $agentId = null) use ($agentRemoves): bool {
				$this->removals[] = $agentId;
				return ($agentId === null || $agentRemoves);
			}
		);

		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->expects($this->once())->method('getValueInt')->with('hermiq', 'talk.editThrottleSeconds', 2)->willReturn($throttle);

		return new TalkTurnService(
			engine: $engine,
			talk: new TalkTurnCollaborators(
				bridge: $bridge,
				roomBinding: $this->createMock(originalClassName: TalkRoomBinding::class),
				userManager: $users,
				userSession: $this->createMock(originalClassName: IUserSession::class)
			),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			options: new TalkTurnOptions(appConfig: $config)
		);
	}//end service()

	/**
	 * A turn of agent-9 in room-1, addressed by message 42.
	 *
	 * @return TalkTurn
	 */
	private function turn(): TalkTurn {
		$turn = new TalkTurn(conversationUuid: 'c1', speakerUid: 'alice');
		$turn->roomToken = 'room-1';
		$turn->agentId = 'agent-9';
		$turn->message = 'hi';
		$turn->messageId = '42';
		return $turn;
	}//end turn()

	/**
	 * A delivered answer resolves the acknowledgement as the agent's bot only.
	 *
	 * @return void
	 */
	public function testADeliveredAnswerResolvesTheAgentsReaction(): void {
		$this->assertTrue($this->service(posted: true, agentRemoves: true)->runTurn(turn: $this->turn()));
		$this->assertSame(['agent-9'], $this->removals);
	}//end testADeliveredAnswerResolvesTheAgentsReaction()

	/**
	 * An answer the room refused is not reported as posted, and the shared bot's reaction is tried after the agent's.
	 *
	 * @return void
	 */
	public function testAnUndeliveredAnswerFallsBackToTheSharedReaction(): void {
		$this->assertFalse($this->service(posted: false, agentRemoves: false)->runTurn(turn: $this->turn()));
		$this->assertSame(['agent-9', null], $this->removals);
	}//end testAnUndeliveredAnswerFallsBackToTheSharedReaction()
}//end class

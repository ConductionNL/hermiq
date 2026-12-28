<?php

/**
 * Hermiq TalkTurnExecutor tests: exactly-once over two executors.
 *
 * @category Tests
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
 *
 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#1-claims-and-dedup
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use OCA\Hermiq\Kernel\Contracts\TalkTurnServiceInterface;
use OCA\Hermiq\Service\Talk\TalkTurnClaims;
use OCA\Hermiq\Service\Talk\TalkTurn;
use OCA\Hermiq\Service\Talk\TalkTurnExecutor;
use OCA\Hermiq\Tests\Unit\Support\InMemoryMemcache;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Claim, run, record.
 *
 *
 * @spec openspec/specs/instant-talk/spec.md#requirement-turns-execute-immediately-with-claim-based-exactly-once-semantics
 */
#[CoversClass(\OCA\Hermiq\Service\Talk\TalkTurnExecutor::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\TalkTurnClaims::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\TalkTurn::class)]
final class TalkTurnExecutorTest extends TestCase {

	/**
	 * A handed-off turn with an id.
	 *
	 * @var array<string, mixed>
	 */
	private const TURN = [
		'conversationUuid' => 'conv-1',
		'speakerUid' => 'alice',
		'message' => 'Hallo',
		'roomToken' => 'room-1',
		'turnId' => 'turn-1',
		'agentId' => 'agent-a',
		'messageId' => '42',
		'chain' => ['hops' => 1],
	];

	/**
	 * The runTurn calls the service received.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $calls = [];

	/**
	 * An executor over the shared cache, recording runTurn calls.
	 *
	 * @param InMemoryMemcache $cache The cache both executors share.
	 *
	 * @return TalkTurnExecutor
	 */
	private function executor(InMemoryMemcache $cache): TalkTurnExecutor {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(true);
		$factory->method('createDistributed')->willReturn($cache);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnArgument(2);
		$claims = new TalkTurnClaims($factory, $appConfig, $this->createMock(LoggerInterface::class));

		$service = $this->createMock(TalkTurnServiceInterface::class);
		$service->method('runTurn')->willReturnCallback(
			function (TalkTurn $turn): bool {
				$this->calls[] = [
					$turn->conversationUuid,
					$turn->speakerUid,
					$turn->message,
					$turn->roomToken,
					$turn->agentId,
					$turn->messageId,
					$turn->chain,
					$turn->turnId,
				];
				return true;
			}
		);

		return new TalkTurnExecutor($claims, $service);
	}//end executor()

	/**
	 * A redelivered turn — the instant path and the queued job both handed the
	 * same message — runs exactly once.
	 *
	 * @return void
	 */
	public function testADoubleDeliveryRunsTheTurnOnce(): void {
		$cache = new InMemoryMemcache();

		$this->assertSame('ran', $this->executor(cache: $cache)->execute(argument: self::TURN));
		$this->assertSame('skipped', $this->executor(cache: $cache)->execute(argument: self::TURN));

		$this->assertCount(1, $this->calls);
		$this->assertSame(
			['conv-1', 'alice', 'Hallo', 'room-1', 'agent-a', '42', ['hops' => 1], 'turn-1'],
			$this->calls[0]
		);
	}//end testADoubleDeliveryRunsTheTurnOnce()

	/**
	 * The queued job finds a live claim of the instant path and does nothing.
	 *
	 * @return void
	 */
	public function testALiveClaimElsewhereSkipsTheTurn(): void {
		$cache = new InMemoryMemcache();
		$cache->add('claim-turn-1', '1', 360);

		$this->assertSame('skipped', $this->executor(cache: $cache)->execute(argument: self::TURN));
		$this->assertSame([], $this->calls);
	}//end testALiveClaimElsewhereSkipsTheTurn()

	/**
	 * A process that died mid-turn leaves a claim but no done marker; once the
	 * claim expires, the queued job runs the turn.
	 *
	 * @return void
	 */
	public function testACrashedTurnIsRecoveredOnceItsClaimExpires(): void {
		$cache = new InMemoryMemcache();
		$cache->add('claim-turn-1', '1', 360);
		$cache->expire(key: 'claim-turn-1');

		$this->assertSame('ran', $this->executor(cache: $cache)->execute(argument: self::TURN));
		$this->assertCount(1, $this->calls);
		$this->assertSame('1', $cache->get('done-turn-1'));
	}//end testACrashedTurnIsRecoveredOnceItsClaimExpires()

	/**
	 * A job enqueued before instant-talk (no turn id) still runs, unclaimed.
	 *
	 * @return void
	 */
	public function testALegacyArgumentRunsUnclaimed(): void {
		$legacy = ['conversationUuid' => 'conv-1', 'speakerUid' => 'alice', 'message' => 'Hallo', 'roomToken' => 'room-1'];
		$cache = new InMemoryMemcache();

		$this->assertSame('ran', $this->executor(cache: $cache)->execute(argument: $legacy));
		$this->assertSame('ran', $this->executor(cache: $cache)->execute(argument: $legacy));
		$this->assertSame('', $this->calls[0][4]);
		$this->assertSame([], $this->calls[0][6]);
		$this->assertSame(expected: '', actual: $this->calls[0][7]);
	}//end testALegacyArgumentRunsUnclaimed()

	/**
	 * A malformed argument is dropped.
	 *
	 * @return void
	 */
	public function testAnInvalidArgumentIsDropped(): void {
		$executor = $this->executor(cache: new InMemoryMemcache());

		$this->assertSame('invalid', $executor->execute(argument: 'nope'));
		$this->assertSame('invalid', $executor->execute(argument: array_merge(self::TURN, ['roomToken' => ''])));
		$this->assertSame([], $this->calls);
	}//end testAnInvalidArgumentIsDropped()

	/**
	 * The second of two quick messages to one agent waits for the first, so the
	 * answers are posted in the order of the messages, even when the second
	 * turn reaches an executor first.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/instant-talk/spec.md#scenario-two-quick-messages-to-one-agent-answer-in-order
	 */
	public function testTwoQuickMessagesToOneAgentAnswerInOrder(): void {
		$cache  = new InMemoryMemcache();
		$first  = self::TURN;
		$second = array_merge(self::TURN, ['turnId' => 'turn-2', 'messageId' => '43', 'message' => 'En nog iets', 'after' => 'turn-1', 'afterUntil' => (time() + 360)]);

		$this->assertSame('busy', $this->executor(cache: $cache)->execute(argument: $second));
		$this->assertSame([], $this->calls);
		$this->assertNull($cache->get('claim-turn-2'), 'A waiting turn takes no claim, so the queued job can run it.');

		$this->assertSame('ran', $this->executor(cache: $cache)->execute(argument: $first));
		$this->assertSame('ran', $this->executor(cache: $cache)->execute(argument: $second));

		$this->assertSame(['Hallo', 'En nog iets'], array_column($this->calls, 2));
	}//end testTwoQuickMessagesToOneAgentAnswerInOrder()

	/**
	 * While one turn of a session runs, another turn of that session waits; a
	 * turn of another agent in the same room does not.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	public function testDifferentAgentsInOneRoomStillRunSideBySide(): void {
		$cache    = new InMemoryMemcache();
		$sameTurn = array_merge(self::TURN, ['turnId' => 'turn-2', 'messageId' => '43']);
		$other    = array_merge(self::TURN, ['turnId' => 'turn-3', 'messageId' => '44', 'agentId' => 'agent-b', 'message' => 'Voor B']);
		$executor = $this->executor(cache: $cache);
		$overlap  = [];

		// While agent-a's first turn runs, hand the other two to the executor.
		$service = $this->createMock(TalkTurnServiceInterface::class);
		$service->method('runTurn')->willReturnCallback(
			function (TalkTurn $turn) use ($cache, $sameTurn, $other, &$overlap): bool {
				$this->calls[] = [$turn->turnId];
				if ($turn->turnId === 'turn-1') {
					$overlap['same']  = $this->executorOver(cache: $cache, service: $this->recorder())->execute(argument: $sameTurn);
					$overlap['other'] = $this->executorOver(cache: $cache, service: $this->recorder())->execute(argument: $other);
				}

				return true;
			}
		);

		$this->assertSame('ran', $this->executorOver(cache: $cache, service: $service)->execute(argument: self::TURN));
		$this->assertSame(['same' => 'busy', 'other' => 'ran'], $overlap);
		$this->assertSame('ran', $executor->execute(argument: $sameTurn), 'Once the first turn is done the session is free again.');
		$this->assertSame('skipped', $executor->execute(argument: self::TURN), 'A redelivered done turn is skipped and frees the session it took.');
		$this->assertSame('ran', $executor->execute(argument: array_merge(self::TURN, ['turnId' => 'turn-4'])));
	}//end testDifferentAgentsInOneRoomStillRunSideBySide()

	/**
	 * A predecessor that never finishes stops holding the session up once the
	 * wait has run out.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	public function testAPredecessorThatNeverFinishesStopsBlockingAfterTheWait(): void {
		$second = array_merge(self::TURN, ['turnId' => 'turn-2', 'after' => 'turn-1', 'afterUntil' => (time() - 1)]);

		$this->assertSame('ran', $this->executor(cache: new InMemoryMemcache())->execute(argument: $second));
		$this->assertCount(1, $this->calls);
	}//end testAPredecessorThatNeverFinishesStopsBlockingAfterTheWait()

	/**
	 * A turn whose run throws still frees its session, so the next turn is not
	 * held up until the session claim expires.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	public function testAFailingTurnFreesItsSession(): void {
		$cache   = new InMemoryMemcache();
		$service = $this->createMock(TalkTurnServiceInterface::class);
		$service->method('runTurn')->willThrowException(new \RuntimeException('boom'));

		try {
			$this->executorOver(cache: $cache, service: $service)->execute(argument: self::TURN);
			$this->fail('The failure must surface.');
		} catch (\RuntimeException $e) {
			$this->assertSame('boom', $e->getMessage());
		}

		$next = array_merge(self::TURN, ['turnId' => 'turn-2']);
		$this->assertSame('ran', $this->executor(cache: $cache)->execute(argument: $next));
	}//end testAFailingTurnFreesItsSession()

	/**
	 * An executor over the shared cache and the given service.
	 *
	 * @param InMemoryMemcache         $cache   The shared cache.
	 * @param TalkTurnServiceInterface $service The service that runs the turn.
	 *
	 * @return TalkTurnExecutor
	 */
	private function executorOver(InMemoryMemcache $cache, TalkTurnServiceInterface $service): TalkTurnExecutor {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(true);
		$factory->method('createDistributed')->willReturn($cache);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnArgument(2);

		return new TalkTurnExecutor(new TalkTurnClaims($factory, $appConfig, $this->createMock(LoggerInterface::class)), $service);
	}//end executorOver()

	/**
	 * A service that records the turn id of every turn it runs.
	 *
	 * @return TalkTurnServiceInterface
	 */
	private function recorder(): TalkTurnServiceInterface {
		$service = $this->createMock(TalkTurnServiceInterface::class);
		$service->method('runTurn')->willReturnCallback(
			function (TalkTurn $turn): bool {
				$this->calls[] = [$turn->turnId];
				return true;
			}
		);

		return $service;
	}//end recorder()
}//end class

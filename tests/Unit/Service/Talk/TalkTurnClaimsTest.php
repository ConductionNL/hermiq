<?php

/**
 * Hermiq TalkTurnClaims tests.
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

use OCA\Hermiq\Service\Talk\TalkTurn;
use OCA\Hermiq\Service\Talk\TalkTurnClaims;
use OCA\Hermiq\Service\Talk\TalkTurnId;
use OCA\Hermiq\Tests\Unit\Support\InMemoryMemcache;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IMemcache;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Claims are insert-only, TTL'd, and remember finished turns.
 *
 *
 * @spec openspec/specs/instant-talk/spec.md#requirement-turns-execute-immediately-with-claim-based-exactly-once-semantics
 */
#[CoversClass(\OCA\Hermiq\Service\Talk\TalkTurnClaims::class)]
#[CoversClass(\OCA\Hermiq\Service\Talk\TalkTurnId::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\TalkTurn::class)]
final class TalkTurnClaimsTest extends TestCase {

	/**
	 * A claim store over the given cache.
	 *
	 * @param ICache|null $cache  The distributed cache, or null for none configured.
	 * @param array       $config App config values by key.
	 * @param LoggerInterface|null $logger An optional logger double.
	 *
	 * @return TalkTurnClaims
	 */
	private function claims(?ICache $cache, array $config = [], ?LoggerInterface $logger = null): TalkTurnClaims {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn($cache !== null);
		if ($cache !== null) {
			$factory->method('createDistributed')->willReturn($cache);
		}

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default): int => ($config[$key] ?? $default)
		);

		return new TalkTurnClaims($factory, $appConfig, ($logger ?? $this->createMock(LoggerInterface::class)));
	}//end claims()

	/**
	 * The turn id is deterministic, names the agent, and is empty without a message id.
	 *
	 * @return void
	 */
	public function testTheTurnIdIsDeterministicPerRoomMessageAndAgent(): void {
		$id = TalkTurnId::derive(roomToken: 'room-1', messageId: '42', agentId: 'agent-a');

		$this->assertSame($id, TalkTurnId::derive(roomToken: 'room-1', messageId: '42', agentId: 'agent-a'));
		$this->assertSame(64, strlen($id));
		$this->assertNotSame($id, TalkTurnId::derive(roomToken: 'room-1', messageId: '42', agentId: 'agent-b'));
		$this->assertNotSame($id, TalkTurnId::derive(roomToken: 'room-1', messageId: '43', agentId: 'agent-a'));
		$this->assertSame('', TalkTurnId::derive(roomToken: 'room-1', messageId: '', agentId: 'agent-a'));
	}//end testTheTurnIdIsDeterministicPerRoomMessageAndAgent()

	/**
	 * Two stores sharing one cache: only the first claim wins, and a finished
	 * turn is refused even after its claim is gone.
	 *
	 * @return void
	 */
	public function testOnlyOneExecutorHoldsAClaimAndADoneTurnStaysDone(): void {
		$cache = new InMemoryMemcache();
		$web = $this->claims(cache: $cache);
		$cron = $this->claims(cache: $cache);

		$this->assertTrue($web->isAtomic());
		$this->assertTrue($web->claim(turnId: 'turn-1'));
		$this->assertFalse($cron->claim(turnId: 'turn-1'), 'A live claim must refuse a second executor.');

		$web->markDone(turnId: 'turn-1');
		$this->assertFalse($cache->hasKey('claim-turn-1'), 'Finishing releases the claim.');
		$this->assertFalse($cron->claim(turnId: 'turn-1'), 'A finished turn must never run again.');
	}//end testOnlyOneExecutorHoldsAClaimAndADoneTurnStaysDone()

	/**
	 * A claim that expired without the turn finishing is claimable again —
	 * the queue's crash recovery.
	 *
	 * @return void
	 */
	public function testAnExpiredClaimCanBeTakenAgain(): void {
		$cache = new InMemoryMemcache();
		$claims = $this->claims(cache: $cache);

		$this->assertTrue($claims->claim(turnId: 'turn-1'));
		$cache->expire(key: 'claim-turn-1');

		$this->assertTrue($claims->claim(turnId: 'turn-1'));
	}//end testAnExpiredClaimCanBeTakenAgain()

	/**
	 * The claim TTL is never at or below the turn timeout budget.
	 *
	 * @return void
	 */
	public function testTheClaimTtlOutlivesTheTimeoutBudget(): void {
		$cache = new InMemoryMemcache();
		$this->claims(cache: $cache, config: [TalkTurnClaims::TIMEOUT_KEY => 120])->claim(turnId: 'a');
		$this->assertSame(180, $cache->ttls['claim-a'], 'Default TTL is the budget plus a minute.');

		$this->claims(cache: $cache, config: [TalkTurnClaims::TIMEOUT_KEY => 120, TalkTurnClaims::CLAIM_TTL_KEY => 30])->claim(turnId: 'b');
		$this->assertSame(121, $cache->ttls['claim-b'], 'A TTL configured below the budget is raised above it.');
	}//end testTheClaimTtlOutlivesTheTimeoutBudget()

	/**
	 * Without a distributed memcache claims are not atomic and every claim is
	 * granted, so turns keep running as before; an empty turn id is always granted.
	 *
	 * @return void
	 */
	public function testWithoutAMemcacheClaimsAreGrantedAndNotAtomic(): void {
		$none = $this->claims(cache: null);
		$this->assertFalse($none->isAtomic());
		$this->assertTrue($none->claim(turnId: 'turn-1'));
		$this->assertTrue($none->claim(turnId: 'turn-1'));

		$plain = $this->claims(cache: $this->createMock(ICache::class));
		$this->assertFalse($plain->isAtomic(), 'A cache without add() cannot arbitrate.');

		$atomic = $this->claims(cache: new InMemoryMemcache());
		$this->assertTrue($atomic->claim(turnId: ''));
		$this->assertTrue($atomic->claim(turnId: ''));
	}//end testWithoutAMemcacheClaimsAreGrantedAndNotAtomic()

	/**
	 * APCu configured as the distributed cache is not shared with the CLI cron, so it
	 * cannot arbitrate a claim: the store is not atomic and turns stay on the job.
	 *
	 * @return void
	 */
	public function testAnApcuCacheIsNotAtomic(): void {
		// Under CI the server's real APCu class is loaded: mock that one. Elsewhere a mock class of
		// its own takes the name, so the alias never reaches another test's memcache.
		if (class_exists(class: 'OC\\Memcache\\APCu') === true) {
			$apcu = $this->getMockBuilder(className: 'OC\\Memcache\\APCu')->disableOriginalConstructor()->getMock();
		} else {
			$apcu = $this->getMockBuilder(className: IMemcache::class)->setMockClassName(name: 'HermiqApcuStandIn')->getMock();
			class_alias('HermiqApcuStandIn', 'OC\\Memcache\\APCu');
		}

		$claims = $this->claims(cache: $apcu);
		$this->assertFalse(condition: $claims->isAtomic(), message: 'APCu is per-process memory.');
		$this->assertTrue(condition: $claims->claim(turnId: 'turn-1'));
		$this->assertTrue(condition: $claims->isAtomic() === false && $this->claims(cache: new InMemoryMemcache())->isAtomic());
	}//end testAnApcuCacheIsNotAtomic()

	/**
	 * A failing cache grants the claim rather than losing the turn.
	 *
	 * @return void
	 */
	public function testAFailingCacheGrantsTheClaim(): void {
		$cache = $this->createMock(IMemcache::class);
		$cache->method('get')->willThrowException(new RuntimeException('redis down'));

		$this->assertTrue($this->claims(cache: $cache)->claim(turnId: 'turn-1'));
	}//end testAFailingCacheGrantsTheClaim()

	/**
	 * The instant-turn slots respect the cap and are released.
	 *
	 * @return void
	 */
	public function testInstantSlotsRespectTheCap(): void {
		$cache = new InMemoryMemcache();
		$claims = $this->claims(cache: $cache);

		$this->assertTrue($claims->takeSlot(cap: 2));
		$this->assertTrue($claims->takeSlot(cap: 2));
		$this->assertFalse($claims->takeSlot(cap: 2), 'The third concurrent instant turn stays queued.');
		$this->assertSame(2, $cache->get('instant-running'), 'A refused slot is given back.');

		$claims->releaseSlot();
		$this->assertTrue($claims->takeSlot(cap: 2));

		$this->assertFalse($this->claims(cache: null)->takeSlot(cap: 2), 'No memcache, no instant turns.');
	}//end testInstantSlotsRespectTheCap()

	/**
	 * A failing cache never breaks done-marking or slot counting: it is logged, and a slot is refused.
	 *
	 * @return void
	 */
	public function testAFailingCacheIsLoggedAndRefusesASlot(): void {
		$cache = $this->createMock(IMemcache::class);
		$cache->method('set')->willThrowException(new RuntimeException('redis down'));
		$cache->method('inc')->willThrowException(new RuntimeException('redis down'));
		$cache->method('dec')->willThrowException(new RuntimeException('redis down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('Could not record the turn as done'));
		$logger->expects($this->exactly(2))->method('debug');
		$claims = $this->claims(cache: $cache, logger: $logger);

		$claims->markDone(turnId: 'turn-1');
		$this->assertFalse($claims->takeSlot(cap: 2));
		$claims->releaseSlot();
	}//end testAFailingCacheIsLoggedAndRefusesASlot()

	/**
	 * Without a memcache, releasing a slot or marking a turn done touches nothing.
	 *
	 * @return void
	 */
	public function testReleasingWithoutACacheIsANoop(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method($this->anything());
		$claims = $this->claims(cache: null, logger: $logger);
		$claims->releaseSlot();
		$claims->markDone(turnId: 'turn-1');
		$this->assertFalse($this->claims(cache: null)->isAtomic());
	}//end testReleasingWithoutACacheIsANoop()

	/**
	 * Each hand-off names the turn handed off before it in the same (room,
	 * agent) session, and nothing across sessions.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	public function testEachHandOffNamesThePrecedingTurnOfItsSession(): void {
		$claims = $this->claims(cache: new InMemoryMemcache());

		$this->assertSame('', $claims->precedingTurn(turn: $this->turn(roomToken: 'room-1', agentId: 'agent-a', turnId: 't1')));
		$this->assertSame('t1', $claims->precedingTurn(turn: $this->turn(roomToken: 'room-1', agentId: 'agent-a', turnId: 't2')));
		$this->assertSame('', $claims->precedingTurn(turn: $this->turn(roomToken: 'room-1', agentId: 'agent-b', turnId: 't3')), 'Another agent is another session.');
		$this->assertSame('', $claims->precedingTurn(turn: $this->turn(roomToken: 'room-2', agentId: 'agent-a', turnId: 't4')), 'Another room is another session.');
		$this->assertSame('t2', $claims->precedingTurn(turn: $this->turn(roomToken: 'room-1', agentId: 'agent-a', turnId: 't5')));
		$this->assertSame('', $claims->precedingTurn(turn: $this->turn(roomToken: 'room-1', agentId: 'agent-a', turnId: 't5')), 'A redelivered turn does not wait for itself.');
		$this->assertSame('', $this->claims(cache: null)->precedingTurn(turn: $this->turn(roomToken: 'room-1', agentId: 'agent-a', turnId: 't6')), 'Without a memcache nothing is ordered.');
	}//end testEachHandOffNamesThePrecedingTurnOfItsSession()

	/**
	 * One turn holds a session at a time, and releasing it frees it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	public function testOneTurnHoldsASessionAtATime(): void {
		$claims = $this->claims(cache: new InMemoryMemcache());

		$this->assertTrue($claims->claimSession(roomToken: 'room-1', agentId: 'agent-a'));
		$this->assertFalse($claims->claimSession(roomToken: 'room-1', agentId: 'agent-a'));
		$this->assertTrue($claims->claimSession(roomToken: 'room-1', agentId: 'agent-b'), 'Another agent in the room is not held up.');
		$claims->releaseSession(roomToken: 'room-1', agentId: 'agent-a');
		$this->assertTrue($claims->claimSession(roomToken: 'room-1', agentId: 'agent-a'));

		$this->assertTrue($claims->claim(turnId: 't1'));
		$this->assertFalse($claims->isDone(turnId: 't1'));
		$claims->markDone(turnId: 't1');
		$this->assertTrue($claims->isDone(turnId: 't1'));

		$none = $this->claims(cache: null);
		$this->assertTrue($none->claimSession(roomToken: 'room-1', agentId: 'agent-a'));
		$this->assertTrue($none->claimSession(roomToken: 'room-1', agentId: 'agent-a'), 'Without a memcache sessions are not held.');
		$this->assertTrue($none->isDone(turnId: 't1'), 'Without a memcache nothing waits on a turn.');
	}//end testOneTurnHoldsASessionAtATime()

	/**
	 * A failing cache never blocks a turn on its session: the session is
	 * granted and the predecessor counts as done.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	public function testAFailingCacheNeverBlocksASession(): void {
		$cache = $this->createMock(IMemcache::class);
		foreach (['get', 'set', 'add', 'remove'] as $method) {
			$cache->method($method)->willThrowException(new RuntimeException('redis down'));
		}

		$claims = $this->claims(cache: $cache);

		$this->assertSame('', $claims->precedingTurn(turn: $this->turn(roomToken: 'room-1', agentId: 'agent-a', turnId: 't1')));
		$this->assertTrue($claims->isDone(turnId: 't0'));
		$this->assertTrue($claims->claimSession(roomToken: 'room-1', agentId: 'agent-a'));
		$claims->releaseSession(roomToken: 'room-1', agentId: 'agent-a');
	}//end testAFailingCacheNeverBlocksASession()

	/**
	 * A turn for the given session and id.
	 *
	 * @param string $roomToken The room.
	 * @param string $agentId   The agent.
	 * @param string $turnId    The turn id.
	 *
	 * @return TalkTurn
	 */
	private function turn(string $roomToken, string $agentId, string $turnId): TalkTurn {
		$turn = new TalkTurn(conversationUuid: 'conv-1', speakerUid: 'alice');
		$turn->roomToken = $roomToken;
		$turn->agentId   = $agentId;
		$turn->turnId    = $turnId;

		return $turn;
	}//end turn()
}//end class

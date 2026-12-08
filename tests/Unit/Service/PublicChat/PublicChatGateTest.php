<?php

/**
 * Unit tests for PublicChatGate's fallbacks.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\PublicChat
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

namespace OCA\Hermiq\Tests\Unit\Service\PublicChat;

use DateTime;
use OCA\Hermiq\Service\Agent\AgentAvailability;
use OCA\Hermiq\Service\AiFeatureService;
use OCA\Hermiq\Service\PublicChat\PublicChannelStore;
use OCA\Hermiq\Service\PublicChat\PublicChatGate;
use OCA\Hermiq\Service\PublicChat\PublicChatRefusedException;
use OCA\Hermiq\Service\TenantKillSwitch;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * PublicChatGate: an unreadable feature refuses, a non-positive limit falls back to the
 * default, and a missing cache counts nothing.
 *
 * @covers \OCA\Hermiq\Service\PublicChat\PublicChatGate
 * @uses \OCA\Hermiq\Service\PublicChat\PublicChatRefusedException
 * @uses \OCA\Hermiq\Service\TenantKillSwitch
 */
class PublicChatGateTest extends TestCase {

	/**
	 * Mock feature service.
	 *
	 * @var AiFeatureService&MockObject
	 */
	private AiFeatureService $features;

	/**
	 * Mock cache factory.
	 *
	 * @var ICacheFactory&MockObject
	 */
	private ICacheFactory $caches;

	/**
	 * Mock logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Wire fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->features = $this->createMock(AiFeatureService::class);
		$this->caches   = $this->createMock(ICacheFactory::class);
		$this->logger   = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * Build the gate.
	 *
	 * @return PublicChatGate
	 */
	private function gate(): PublicChatGate {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime('2026-12-07 10:00:00'));
		$logger = $this->createMock(LoggerInterface::class);

		return new PublicChatGate(
			store: $this->createMock(PublicChannelStore::class),
			features: $this->features,
			killSwitch: new TenantKillSwitch(objectService: $this->createMock(ObjectService::class), logger: $logger),
			availability: new AgentAvailability(),
			caches: $this->caches,
			time: $time,
			logger: $this->logger,
		);
	}//end gate()

	/**
	 * A feature that cannot be read counts as off: the turn is refused.
	 *
	 * @return void
	 */
	public function testAnUnreadableFeatureRefusesTheTurn(): void {
		$this->features->method('findBySlugForOrganisation')->willThrowException(new RuntimeException('register down'));
		$this->logger->expects($this->once())->method('info')->with(
			$this->stringContains('was not answered: feature off'),
			$this->anything()
		);

		$this->expectException(PublicChatRefusedException::class);
		$this->gate()->runnableAgent(channel: ['id' => 'c1', 'enabled' => true, 'tenantId' => 'org-1', 'agentId' => 'a1']);
	}//end testAnUnreadableFeatureRefusesTheTurn()

	/**
	 * A non-positive daily limit falls back to the default limit.
	 *
	 * @return void
	 */
	public function testANonPositiveLimitFallsBackToTheDefault(): void {
		$count = PublicChatGate::DEFAULT_DAILY_LIMIT - 1;
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(static function () use (&$count): int {
			return $count;
		});
		$cache->expects($this->once())->method('set')
			->with('questions:c1:20261207', PublicChatGate::DEFAULT_DAILY_LIMIT, 90000);
		$this->caches->method('createDistributed')->willReturn($cache);
		$gate = $this->gate();

		// One below the default: still counted.
		$gate->countQuestion(channel: ['id' => 'c1', 'dailyQuestionLimit' => 0]);

		// At the default: refused with a 429.
		$count = PublicChatGate::DEFAULT_DAILY_LIMIT;
		try {
			$gate->countQuestion(channel: ['id' => 'c1', 'dailyQuestionLimit' => -3]);
			$this->fail('the default limit must apply');
		} catch (PublicChatRefusedException $e) {
			$this->assertSame(429, $e->getCode());
			$this->assertSame(PublicChatRefusedException::LIMIT_REACHED, $e->getMessage());
		}
	}//end testANonPositiveLimitFallsBackToTheDefault()

	/**
	 * Without a cache nothing is counted and nothing is refused.
	 *
	 * @return void
	 */
	public function testWithoutACacheNothingIsCounted(): void {
		$this->caches->expects($this->once())->method('createDistributed')
			->willThrowException(new RuntimeException('no cache backend'));
		$gate = $this->gate();

		$gate->countQuestion(channel: ['id' => 'c1', 'dailyQuestionLimit' => 1]);
	}//end testWithoutACacheNothingIsCounted()
}//end class

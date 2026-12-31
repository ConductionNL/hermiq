<?php

/**
 * Coverage tests for ProviderFallbackLoop: no chain or no cooldown, a cooling hop
 * and an injected clock.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ProviderFallbackLoop;
use OCA\Hermiq\Service\Engine\ResponseTurnRun;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\Hermiq\Service\Llm\ProviderCallFailedException;
use OCA\Hermiq\Service\Llm\ProviderCooldown;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\Engine\ProviderFallbackLoop::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ResponseTurnRun::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnProgress::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\RunTraceCollector::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\RunProviderRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ChatDriver::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ProviderCallFailedException::class)]
class ProviderFallbackLoopCoverageTest extends TestCase {

	/**
	 * A turn whose first provider is anthropic, in organisation org-1.
	 *
	 * @return ResponseTurnRun
	 */
	private function turn(): ResponseTurnRun {
		$run = new ResponseTurnRun(userMessage: 'Hello', context: ['text' => '', 'sources' => []]);
		$run->progress->organisation = 'org-1';
		$run->progress->driver = new ChatDriver(provider: 'anthropic', chat: null, model: 'claude-opus-4-8');
		$run->trace = new RunTraceCollector();
		return $run;
	}//end turn()

	/**
	 * Without a chain, or without a cooldown, the first provider is never cooling.
	 *
	 * @return void
	 */
	public function testNoChainOrNoCooldownIsNeverCooling(): void {
		$cooldown = $this->createMock(ProviderCooldown::class);
		$cooldown->expects($this->never())->method('isCooling');

		$this->assertFalse((new ProviderFallbackLoop(hops: [], cooldown: $cooldown))->firstIsCooling(run: $this->turn()));
		$this->assertFalse((new ProviderFallbackLoop(hops: [['provider' => 'ollama', 'model' => 'qwen2.5']]))->firstIsCooling(run: $this->turn()));
	}//end testNoChainOrNoCooldownIsNeverCooling()

	/**
	 * A hop whose provider is cooling down is recorded as cooling and never called.
	 *
	 * @return void
	 */
	public function testACoolingHopIsRecordedAndSkipped(): void {
		$cooldown = $this->createMock(ProviderCooldown::class);
		$cooldown->method('isCooling')->willReturnCallback(static fn (string $organisation, string $provider): bool => $provider === 'openai');
		$run    = $this->turn();
		$called = [];
		$loop   = new ProviderFallbackLoop(
			hops: [['provider' => 'openai', 'model' => 'gpt-5'], ['provider' => 'ollama', 'model' => 'qwen2.5']],
			cooldown: $cooldown
		);

		$text = $loop->recover(
			run: $run,
			failure: ProviderCallFailedException::fromHttpStatus(status: 429, message: 'Too many'),
			startedAt: microtime(true),
			driverFor: static fn (string $provider, string $model): ChatDriver => new ChatDriver(provider: $provider, chat: null, model: $model),
			answer: static function (ChatDriver $driver) use (&$called): string {
				$called[] = $driver->provider;
				return 'from '.$driver->provider;
			}
		);

		$this->assertSame('from ollama', $text);
		$this->assertSame(['ollama'], $called);
		$attempts = $run->trace->providerRecord()->attempts();
		$this->assertSame(['failed', 'cooling', 'answered'], array_column($attempts, 'outcome'));
		$this->assertSame(
			['provider' => 'openai', 'model' => 'gpt-5', 'outcome' => 'cooling', 'reason' => 'cooling', 'durationMs' => 0, 'received' => false],
			$attempts[1]
		);
	}//end testACoolingHopIsRecordedAndSkipped()

	/**
	 * The injected clock times every attempt.
	 *
	 * @return void
	 */
	public function testTheInjectedClockTimesTheAttempts(): void {
		$run  = $this->turn();
		$loop = new ProviderFallbackLoop(hops: [['provider' => 'ollama', 'model' => 'qwen2.5']], clock: static fn (): float => 12.5);

		$text = $loop->recover(
			run: $run,
			failure: ProviderCallFailedException::fromHttpStatus(status: 429, message: 'Too many'),
			startedAt: 10.0,
			driverFor: static fn (string $provider, string $model): ChatDriver => new ChatDriver(provider: $provider, chat: null, model: $model),
			answer: static fn (ChatDriver $driver): string => 'from '.$driver->provider
		);

		$this->assertSame('from ollama', $text);
		$this->assertSame([2500, 0], array_column($run->trace->providerRecord()->attempts(), 'durationMs'));
	}//end testTheInjectedClockTimesTheAttempts()
}//end class

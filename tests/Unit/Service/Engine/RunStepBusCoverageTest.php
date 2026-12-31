<?php

/**
 * RunStepBus: a cache that throws never breaks the tool call or the chat.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/warm-start-and-cli-step-visibility/specs/warm-start-and-cli-step-visibility/spec.md#requirement-a-cli-turns-tool-calls-are-visible-in-the-chat
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\RunStepBus;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\Engine\RunStepBus::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolStep::class)]
final class RunStepBusCoverageTest extends TestCase {

	/**
	 * A bus over a cache whose every call throws.
	 *
	 * @param ICache $cache The cache.
	 *
	 * @return RunStepBus
	 */
	private function bus(ICache $cache): RunStepBus {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);
		return new RunStepBus($factory);
	}

	public function testAFailingWriteIsSwallowed(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);
		$cache->expects($this->once())->method('set')->willThrowException(new RuntimeException('down'));

		$this->bus(cache: $cache)->record(conversationId: 'c-1', toolName: 't', arguments: [], result: 'r', durationMs: 1);
	}

	public function testAFailingReadGivesNoSteps(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willThrowException(new RuntimeException('down'));

		self::assertSame([], $this->bus(cache: $cache)->read(conversationId: 'c-1'));
	}

	public function testAFailingClearIsSwallowedAndDrainStillAnswers(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(json_encode([['name' => 't']]));
		$cache->expects($this->once())->method('remove')->willThrowException(new RuntimeException('down'));

		self::assertSame([['name' => 't']], $this->bus(cache: $cache)->drain(conversationId: 'c-1'));
	}
}

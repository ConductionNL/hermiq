<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Service\Engine
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 * @link      https://github.com/ConductionNL/hermiq
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ResponseTurnRun;
use OCA\Hermiq\Service\Engine\TurnPerformanceLog;
use OCA\Hermiq\Service\Engine\TurnProgress;
use OCA\Hermiq\Service\Llm\ChatDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The line joins the turn to the runner's log by a hashed key and carries the answer length.
 */
#[CoversClass(\OCA\Hermiq\Service\Engine\TurnPerformanceLog::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ResponseTurnRun::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ChatDriver::class)]
class TurnPerformanceLogTest extends TestCase {

	/**
	 * A bound agent logs its conversation, provider, model, answer length and hashed turn key.
	 *
	 * @return void
	 */
	public function testTheLineCarriesTheTurnsIdentityAndTheAnswerLength(): void {
		$run = new ResponseTurnRun(userMessage: 'Hello', context: []);
		$run->conversationId = 'conv-1';
		$run->progress = new TurnProgress();
		$run->progress->cliAgentId = 'agent-1';
		$run->progress->driver = new ChatDriver(provider: 'openai-compatible', chat: null, model: 'm-1');

		$captured = null;
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')->willReturnCallback(
			function (string $message, array $context) use (&$captured): void {
				$captured = $context;
			}
		);

		(new TurnPerformanceLog(logger: $logger))->record(run: $run, response: 'four');

		$this->assertSame('conv-1', $captured['conversationId']);
		$this->assertSame('agent-1', $captured['agentId']);
		$this->assertSame('openai-compatible', $captured['provider']);
		$this->assertSame('m-1', $captured['model']);
		$this->assertSame(4, $captured['responseLength']);
		$this->assertSame(substr(hash('sha256', 'conv-1|agent-1|m-1'), 0, 12), $captured['turnKey']);
		$this->assertArrayHasKey('total', $captured['timings']);
	}
}

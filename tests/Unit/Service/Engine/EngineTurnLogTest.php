<?php

/**
 * Hermiq EngineTurnLog unit tests (the start and failure log lines of an engine turn).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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
 * @spec exclude Log helper of the engine, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use Exception;
use OCA\Hermiq\Service\Engine\EngineTurnLog;
use OCA\Hermiq\Service\Engine\EngineTurnRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for EngineTurnLog.
 */
class EngineTurnLogTest extends TestCase {

	/**
	 * The start line names the conversation and the user and gives the message length, never the message itself.
	 *
	 * @return void
	 */
	public function testTheStartLineNamesTheTurnWithoutTheMessage(): void {
		$logger = $this->createMock(type: LoggerInterface::class);
		$logger->expects($this->never())->method('error');
		$logger->expects($this->once())->method('info')->with(
			'[Engine] Processing message',
			$this->callback(
				callback: static fn (array $context): bool => $context['conversationId'] === 'conv-7'
					&& $context['userId'] === 'alice'
					&& $context['messageLength'] === 21
					&& in_array('What is due tomorrow?', $context, true) === false
			)
		);

		$request = new EngineTurnRequest(conversationId: 'conv-7', userId: 'alice', userMessage: 'What is due tomorrow?');
		(new EngineTurnLog(logger: $logger))->start(request: $request);
	}//end testTheStartLineNamesTheTurnWithoutTheMessage()

	/**
	 * An empty message is logged with length zero.
	 *
	 * @return void
	 */
	public function testAnEmptyMessageHasLengthZero(): void {
		$logger = $this->createMock(type: LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with(
			$this->anything(),
			$this->callback(callback: static fn (array $context): bool => $context['messageLength'] === 0)
		);

		(new EngineTurnLog(logger: $logger))->start(request: new EngineTurnRequest(conversationId: 'conv-1', userId: 'bob', userMessage: ''));
	}//end testAnEmptyMessageHasLengthZero()

	/**
	 * A failure is logged as an error with the error's message.
	 *
	 * @return void
	 */
	public function testAFailureIsAnErrorWithItsMessage(): void {
		$logger = $this->createMock(type: LoggerInterface::class);
		$logger->expects($this->never())->method('info');
		$logger->expects($this->once())->method('error')->with(
			'[Engine] Message processing failed',
			$this->callback(callback: static fn (array $context): bool => $context['error'] === 'the model timed out')
		);

		(new EngineTurnLog(logger: $logger))->failure(error: new Exception('the model timed out'));
	}//end testAFailureIsAnErrorWithItsMessage()
}//end class

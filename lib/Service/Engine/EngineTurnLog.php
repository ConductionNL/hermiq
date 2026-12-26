<?php

/**
 * Hermiq EngineTurnLog.
 *
 * Logs the start and the failure of one engine turn.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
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
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#1-port-the-chat-engine
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use Exception;
use Psr\Log\LoggerInterface;

/**
 * The log lines of one engine turn.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#1-port-the-chat-engine
 */
final class EngineTurnLog {

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Log that a message is being processed.
	 *
	 * @param EngineTurnRequest $request The turn request.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#1-port-the-chat-engine
	 */
	public function start(EngineTurnRequest $request): void {
		$this->logger->info(
			message: '[Engine] Processing message',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'conversationId' => $request->conversationId,
				'userId' => $request->userId,
				'messageLength' => strlen($request->userMessage),
			]
		);

	}//end start()

	/**
	 * Log that processing a message failed.
	 *
	 * @param Exception $error The failure.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#1-port-the-chat-engine
	 */
	public function failure(Exception $error): void {
		$this->logger->error(
			message: '[Engine] Message processing failed',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'error' => $error->getMessage(),
			]
		);

	}//end failure()
}//end class

<?php

/**
 * Tests for EngineTurnRequest.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\EngineTurnRequest;
use PHPUnit\Framework\TestCase;

/**
 * An unset optional input reads as a caller that never passed it.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#1-port-the-chat-engine
 */
class EngineTurnRequestTest extends TestCase {

	/**
	 * A new request carries the three required inputs and every default.
	 *
	 * @return void
	 */
	public function testANewRequestCarriesItsInputsAndTheDefaults(): void {
		$request = new EngineTurnRequest(conversationId: 'conv-1', userId: 'alice', userMessage: 'Wanneer?');

		$this->assertSame(['conv-1', 'alice', 'Wanneer?'], [$request->conversationId, $request->userId, $request->userMessage]);
		$this->assertSame([[], [], [], []], [$request->selectedViews, $request->selectedTools, $request->ragSettings, $request->context]);
		$this->assertNull($request->channel);
		$this->assertNull($request->trace);
		$this->assertFalse($request->dryRun);
		$this->assertNull($request->skillSetOverride);
		$this->assertNull($request->authorId);
		$this->assertNull($request->authorDisplayName);
		$this->assertSame([], $request->attachments);
		$this->assertNull($request->turnChannel);
		$this->assertFalse($request->answerCacheBypass);

	}//end testANewRequestCarriesItsInputsAndTheDefaults()
}//end class

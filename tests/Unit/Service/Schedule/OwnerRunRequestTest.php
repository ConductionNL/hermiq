<?php

/**
 * Tests for OwnerRunRequest.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Service\Schedule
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

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use OCA\Hermiq\Service\Schedule\OwnerRunRequest;
use PHPUnit\Framework\TestCase;

/**
 * An unset optional input reads as a caller that never passed it.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
 */
class OwnerRunRequestTest extends TestCase {

	/**
	 * A new request carries the three required inputs and every default.
	 *
	 * @return void
	 */
	public function testANewRequestCarriesItsInputsAndTheDefaults(): void {
		$request = new OwnerRunRequest(owner: 'alice', agentId: 'agent-1', prompt: 'Vat samen');

		$this->assertSame(['alice', 'agent-1', 'Vat samen'], [$request->owner, $request->agentId, $request->prompt]);
		$this->assertSame('', $request->organisation);
		$this->assertFalse($request->dryRun);
		$this->assertFalse($request->forceOwner);
		$this->assertNull($request->anchor);
		$this->assertNull($request->skillSetOverride);
		$this->assertSame([], $request->startValues);
		$this->assertNull($request->continueSessionUuid);

	}//end testANewRequestCarriesItsInputsAndTheDefaults()
}//end class

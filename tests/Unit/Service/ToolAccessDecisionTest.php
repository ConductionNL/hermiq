<?php

/**
 * ToolAccessDecision: a request is decided only while pending, and only as it was shown.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\ToolAccessDecision;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The stale-decision guard.
 */
#[CoversClass(\OCA\Hermiq\Service\ToolAccessDecision::class)]
final class ToolAccessDecisionTest extends TestCase {

	/**
	 * A pending request shown with its own tool has no conflict.
	 *
	 * @return void
	 */
	public function testAPendingRequestAsShownMayBeDecided(): void {
		$this->assertNull((new ToolAccessDecision())->conflict(stored: ['status' => 'pending', 'toolId' => 'files.read'], shownToolId: 'files.read'));
	}//end testAPendingRequestAsShownMayBeDecided()

	/**
	 * A decided request, or one shown with another or no tool, is a conflict.
	 *
	 * @return void
	 */
	public function testDecidedOrChangedRequestsConflict(): void {
		$decision = new ToolAccessDecision();

		$this->assertSame('This request is already decided.', $decision->conflict(stored: ['status' => 'granted', 'toolId' => 'x'], shownToolId: 'x'));
		$this->assertSame('This request is already decided.', $decision->conflict(stored: [], shownToolId: 'x'));
		$changed = 'This request changed since it was shown. Reload it before deciding.';
		$this->assertSame($changed, $decision->conflict(stored: ['status' => 'pending', 'toolId' => 'y'], shownToolId: 'x'));
		$this->assertSame($changed, $decision->conflict(stored: ['status' => 'pending', 'toolId' => ''], shownToolId: ''));
	}//end testDecidedOrChangedRequestsConflict()
}//end class

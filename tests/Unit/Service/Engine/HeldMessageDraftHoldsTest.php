<?php

/**
 * Tests for HeldMessageDraft::holds().
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\HeldMessageDraft;
use OCA\Hermiq\Service\Engine\ToolRefusals;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\Engine\HeldMessageDraft::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolRefusals::class)]
#[CoversClass(HeldMessageDraft::class)]
#[UsesClass(ToolRefusals::class)]
class HeldMessageDraftHoldsTest extends TestCase {
	/**
	 * Build the draft holder with the agent's hold setting.
	 *
	 * @param bool $holdOutput Whether the agent's owner holds its output.
	 *
	 * @return HeldMessageDraft The holder.
	 */
	private function holder(bool $holdOutput): HeldMessageDraft {
		return new HeldMessageDraft(refusals: new ToolRefusals(trace: null, channel: null), holdOutput: $holdOutput);
	}//end holder()

	/**
	 * The mail tool and a tool declaring sendsMessage are held; a plain tool is not.
	 *
	 * @return void
	 */
	public function testHoldsMailAndSendsMessageToolsOnly(): void {
		$holder = $this->holder(holdOutput: true);

		$this->assertTrue($holder->holds(toolId: 'hermiq.sendMail', descriptor: null));
		$this->assertTrue($holder->holds(toolId: 'x.post', descriptor: ['sendsMessage' => true]));
		$this->assertFalse($holder->holds(toolId: 'x.read', descriptor: ['sendsMessage' => false]));
		$this->assertFalse($holder->holds(toolId: 'x.read', descriptor: null));
	}//end testHoldsMailAndSendsMessageToolsOnly()

	/**
	 * Nothing is held when the owner does not hold the agent's output.
	 *
	 * @return void
	 */
	public function testHoldsNothingWhenOutputIsNotHeld(): void {
		$this->assertFalse($this->holder(holdOutput: false)->holds(toolId: 'hermiq.sendMail', descriptor: ['sendsMessage' => true]));
	}//end testHoldsNothingWhenOutputIsNotHeld()
}//end class

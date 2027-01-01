<?php

/**
 * Hermiq FlowTurnTest.
 *
 * A flow turn is complete only when it names the agent, the conversation and the owner.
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
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Handoff;

use OCA\Hermiq\Service\Handoff\FlowTurn;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FlowTurn::class)]
final class FlowTurnTest extends TestCase {

	public function testATurnNamingAllThreeIsComplete(): void {
		$this->assertTrue((new FlowTurn('agent-1', 'conversation-1', 'alice'))->isComplete());
	}//end testATurnNamingAllThreeIsComplete()

	/**
	 * Each turn lacks exactly one of the three names.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function incompleteTurns(): array {
		return [
			'no agent'        => ['', 'conversation-1', 'alice'],
			'no conversation' => ['agent-1', '', 'alice'],
			'no owner'        => ['agent-1', 'conversation-1', ''],
		];
	}//end incompleteTurns()

	#[DataProvider('incompleteTurns')]
	public function testATurnMissingAnyNameIsIncomplete(string $agentId, string $conversationId, string $owner): void {
		$this->assertFalse((new FlowTurn($agentId, $conversationId, $owner))->isComplete());
	}//end testATurnMissingAnyNameIsIncomplete()
}//end class

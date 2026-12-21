<?php

/**
 * Hermiq SeededFlowRow unit tests (a bundled flow becomes a disabled, ownerless hermiq Flow row).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair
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
 * @spec openspec/changes/archive/2026-11-24-hermiq-seed-hydra-flows/tasks.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\SeededFlowRow;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for SeededFlowRow.
 */
class SeededFlowRowTest extends TestCase {

	/**
	 * The row carries the bundled definition, belongs to hermiq and starts disabled without an owner.
	 *
	 * @return void
	 */
	public function testRowFromDefinition(): void {
		$flow = (new SeededFlowRow())->from(
			data: [
				'description' => 'Nightly hydra',
				'trigger' => 'cron',
				'cron' => '0 2 * * *',
				'triggerRegister' => 'hermiq',
				'nodes' => [['id' => 'n1']],
				'edges' => [['from' => 'n1', 'to' => 'n2']],
				'limits' => ['maxRuns' => 1],
			],
			name: 'hydra-nightly',
			applicationSlug: 'hydra'
		);

		self::assertSame('hermiq', $flow->getApp());
		self::assertSame('hydra-nightly', $flow->getName());
		self::assertSame('Nightly hydra', $flow->getDescription());
		self::assertSame('cron', $flow->getTrigger());
		self::assertSame('0 2 * * *', $flow->getCron());
		self::assertSame('hermiq', $flow->getTriggerRegister());
		self::assertNull($flow->getTriggerSchema());
		self::assertSame([['id' => 'n1']], $flow->getNodes());
		self::assertSame([['from' => 'n1', 'to' => 'n2']], $flow->getEdges());
		self::assertSame(['maxRuns' => 1], $flow->getLimits());
		self::assertSame('hydra', $flow->getApplicationSlug());
		self::assertFalse($flow->getEnabled());
		self::assertNull($flow->getOwner());
		self::assertNotNull($flow->getCreated());
	}//end testRowFromDefinition()

	/**
	 * Missing fields default to empty values and every row gets a fresh v4 uuid.
	 *
	 * @return void
	 */
	public function testDefaultsAndFreshUuid(): void {
		$rows  = new SeededFlowRow();
		$first = $rows->from(data: [], name: 'a', applicationSlug: '');
		$other = $rows->from(data: [], name: 'b', applicationSlug: '');

		self::assertSame('', $first->getDescription());
		self::assertSame('', $first->getTrigger());
		self::assertSame([], $first->getNodes());
		self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first->getUuid());
		self::assertNotSame($first->getUuid(), $other->getUuid());
	}//end testDefaultsAndFreshUuid()
}//end class

<?php

/**
 * Hermiq BundledFlowSeed unit tests (the seed knows which flow names already exist).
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

use OCA\Hermiq\Repair\BundledFlowSeed;
use OCA\OpenRegister\Db\Flow;
use OCA\OpenRegister\Db\FlowMapper;
use OCA\OpenRegister\Kernel\Contracts\ListQuery;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for BundledFlowSeed.
 */
class BundledFlowSeedTest extends TestCase {

	/**
	 * A flow with a name.
	 *
	 * @param string $name The flow name.
	 *
	 * @return Flow
	 */
	private function flow(string $name): Flow {
		$flow = new Flow();
		$flow->setName($name);
		return $flow;
	}//end flow()

	/**
	 * Existing flow names are read once, trimmed, with a 1000-row page.
	 *
	 * @return void
	 */
	public function testExistingNamesAreTrimmed(): void {
		$mapper = $this->createMock(FlowMapper::class);
		$mapper->expects(self::once())->method('findAllFlows')->with(
			self::anything(),
			self::callback(static fn (ListQuery $q): bool => $q->limit === 1000 && $q->offset === 0)
		)->willReturn([$this->flow(' hydra-nightly '), $this->flow('hydra-review')]);

		$seed = new BundledFlowSeed(mapper: $mapper, organisation: 'org-a', preflight: null);

		self::assertSame(['hydra-nightly' => true, 'hydra-review' => true], $seed->existing);
		self::assertSame('org-a', $seed->organisation);
		self::assertNull($seed->preflight);
	}//end testExistingNamesAreTrimmed()
}//end class

<?php

/**
 * The tool-oversight request value objects.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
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

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\ToolAccessResolution;
use OCA\Hermiq\Controller\ToolGrantUpdate;
use OCA\Hermiq\Controller\ToolInvocationExport;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Controller\ToolAccessResolution::class)]
#[CoversClass(\OCA\Hermiq\Controller\ToolGrantUpdate::class)]
#[CoversClass(\OCA\Hermiq\Controller\ToolInvocationExport::class)]
final class ToolOversightValueObjectsTest extends TestCase {

	/**
	 * Each request carries what it was given.
	 *
	 * @return void
	 */
	public function testTheRequestsCarryTheirFields(): void {
		$agent = new ObjectEntity();
		$resolution = new ToolAccessResolution(agentId: 'a1', requestId: 'r1', agent: $agent, decidedBy: 'alice');
		$this->assertSame(['a1', 'r1', 'alice'], [$resolution->agentId, $resolution->requestId, $resolution->decidedBy]);
		$this->assertSame($agent, $resolution->agent);

		$update = new ToolGrantUpdate(agentId: 'a1', grants: ['files.*']);
		$this->assertSame(['files.*'], $update->grants);

		$export = new ToolInvocationExport(agentId: 'a1', format: 'csv', from: '2026-01-01', to: '2026-02-01');
		$this->assertSame(['a1', 'csv', '2026-01-01', '2026-02-01'], [$export->agentId, $export->format, $export->from, $export->to]);
	}//end testTheRequestsCarryTheirFields()
}//end class

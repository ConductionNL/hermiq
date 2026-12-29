<?php

/**
 * Unit tests for the seed parameter objects RefreshedSeedSkill and SeedSkillRun.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair\Seed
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
 * @spec exclude Parameter objects, no functional requirement of their own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair\Seed;

use OCA\Hermiq\Repair\Seed\RefreshedSeedSkill;
use OCA\Hermiq\Repair\Seed\SeedSkillRun;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The seed parameter objects hold what they are given.
 */
class SeedParameterObjectsTest extends TestCase {
	/**
	 * A refreshed seed skill keeps the stored skill and its payload.
	 *
	 * @return void
	 */
	public function testRefreshedSeedSkillHoldsSkillAndPayload(): void {
		$skill     = new ObjectEntity();
		$refreshed = new RefreshedSeedSkill(skill: $skill, payload: ['name' => 'tender-summary']);

		$this->assertSame($skill, $refreshed->skill);
		$this->assertSame(['name' => 'tender-summary'], $refreshed->payload);
	}//end testRefreshedSeedSkillHoldsSkillAndPayload()

	/**
	 * A seed skill run keeps the object service, the output and the name.
	 *
	 * @return void
	 */
	public function testSeedSkillRunHoldsServiceOutputAndName(): void {
		$service = new stdClass();
		$output  = $this->createStub(IOutput::class);
		$run     = new SeedSkillRun(objectService: $service, output: $output, name: 'meeting-notes-cleanup');

		$this->assertSame($service, $run->objectService);
		$this->assertSame($output, $run->output);
		$this->assertSame('meeting-notes-cleanup', $run->name);
	}//end testSeedSkillRunHoldsServiceOutputAndName()
}//end class

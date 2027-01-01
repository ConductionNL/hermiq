<?php

/**
 * Unit tests for the ModelPolicySeedRun value holder (tenant-model-policy).
 *
 * The run keeps the output channel it was started with and leaves the two
 * services unset until SeedModelPolicies resolves them.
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
 * @spec openspec/changes/archive/2026-07-12-tenant-model-policy/tasks.md#task-9-seed-data
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair;

use Error;
use OCA\Hermiq\Kernel\Contracts\OrganisationModelPolicyServiceInterface;
use OCA\Hermiq\Repair\ModelPolicySeedRun;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ModelPolicySeedRun.
 */
class ModelPolicySeedRunTest extends TestCase {

	/**
	 * The run hands back the very output channel it was started with.
	 *
	 * @return void
	 */
	public function testRunKeepsItsOutputChannel(): void {
		$output = $this->createMock(type: IOutput::class);

		$run = new ModelPolicySeedRun(output: $output);

		$this->assertSame(expected: $output, actual: $run->output);
	}//end testRunKeepsItsOutputChannel()

	/**
	 * The output channel cannot be replaced once the run has started.
	 *
	 * @return void
	 */
	public function testOutputChannelIsReadonly(): void {
		$run = new ModelPolicySeedRun(output: $this->createMock(type: IOutput::class));

		$this->expectException(Error::class);
		$run->output = $this->createMock(type: IOutput::class);
	}//end testOutputChannelIsReadonly()

	/**
	 * Reading a service before the seed step resolved it fails loudly.
	 *
	 * @return void
	 */
	public function testServicesAreUnsetUntilResolved(): void {
		$run = new ModelPolicySeedRun(output: $this->createMock(type: IOutput::class));

		$this->expectException(Error::class);
		$run->policyService;
	}//end testServicesAreUnsetUntilResolved()

	/**
	 * The services assigned by the seed step are returned unchanged.
	 *
	 * @return void
	 */
	public function testResolvedServicesAreReturnedUnchanged(): void {
		$run           = new ModelPolicySeedRun(output: $this->createMock(type: IOutput::class));
		$policyService = $this->createMock(type: OrganisationModelPolicyServiceInterface::class);
		$mapper        = $this->createMock(type: OrganisationMapper::class);

		$run->policyService      = $policyService;
		$run->organisationMapper = $mapper;

		$this->assertSame(expected: $policyService, actual: $run->policyService);
		$this->assertSame(expected: $mapper, actual: $run->organisationMapper);
	}//end testResolvedServicesAreReturnedUnchanged()
}//end class

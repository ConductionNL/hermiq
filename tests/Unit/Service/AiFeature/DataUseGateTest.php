<?php

/**
 * Hermiq DataUseGateTest.
 *
 * DataUseGate refuses a provider that may train on an organisation's data when
 * that organisation requires providers that never do, and lets everything else
 * through.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\AiFeature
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

namespace OCA\Hermiq\Tests\Unit\Service\AiFeature;

use OCA\Hermiq\Service\AiFeature\DataUseGate;
use OCA\Hermiq\Service\AiFeature\DataUseViolationException;
use OCA\Hermiq\Service\AiFeature\ProviderDataUseRegistry;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\AiFeature\DataUseGate
 */
final class DataUseGateTest extends TestCase {

	/**
	 * Build the gate over a policy and a registry with fixed answers.
	 *
	 * @param bool   $requiresNoTraining Whether the organisation requires providers that never train.
	 * @param bool   $neverTrains        Whether the provider declares that it never trains.
	 * @param string $dataUse            The provider's declared data use.
	 *
	 * @return DataUseGate
	 */
	private function gate(bool $requiresNoTraining, bool $neverTrains, string $dataUse='may-train'): DataUseGate {
		$policy = $this->createMock(originalClassName: EffectiveModelPolicy::class);
		$policy->method('requiresNoTraining')->willReturn(value: $requiresNoTraining);
		$registry = $this->createMock(originalClassName: ProviderDataUseRegistry::class);
		$registry->method('neverTrains')->willReturn(value: $neverTrains);
		$registry->method('forProvider')->willReturn(value: ['dataUse' => $dataUse]);

		return new DataUseGate(policies: $policy, registry: $registry);
	}//end gate()

	public function testAnOrganisationWithoutTheRequirementAcceptsAnyProvider(): void {
		$this->gate(requiresNoTraining: false, neverTrains: false)->enforce('conduction', 'openai');

		$this->addToAssertionCount(1);
	}//end testAnOrganisationWithoutTheRequirementAcceptsAnyProvider()

	public function testAProviderThatNeverTrainsIsAcceptedUnderTheRequirement(): void {
		$this->gate(requiresNoTraining: true, neverTrains: true, dataUse: 'never-trains')->enforce('conduction', 'mistral');

		$this->addToAssertionCount(1);
	}//end testAProviderThatNeverTrainsIsAcceptedUnderTheRequirement()

	public function testAProviderThatMayTrainIsRefusedUnderTheRequirement(): void {
		$gate = $this->gate(requiresNoTraining: true, neverTrains: false, dataUse: 'may-train');

		try {
			$gate->enforce('conduction', 'openai');
			$this->fail('The provider should have been refused.');
		} catch (DataUseViolationException $e) {
			$this->assertSame('conduction', $e->organisation);
			$this->assertSame('openai', $e->provider);
			$this->assertSame('may-train', $e->dataUse);
			$this->assertSame(422, $e->getCode());
		}
	}//end testAProviderThatMayTrainIsRefusedUnderTheRequirement()

	public function testTheDeclarationIsTheRegistrysAnswerForTheProvider(): void {
		$gate = $this->gate(requiresNoTraining: false, neverTrains: false, dataUse: 'undeclared');

		$this->assertSame(['dataUse' => 'undeclared'], $gate->declaration('openai'));
	}//end testTheDeclarationIsTheRegistrysAnswerForTheProvider()
}//end class

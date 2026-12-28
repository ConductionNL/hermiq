<?php

/**
 * Hermiq LearnerSignalScopeTest.
 *
 * LearnerSignalScope narrows a learner-signal query to one learner: the filter
 * it adds is the learner's uid on the schema's own owner field, and nothing
 * when the schema has no such field.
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

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\LearnerSignalScope;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\LearnerSignalScope
 */
final class LearnerSignalScopeTest extends TestCase {

	public function testFiltersOnTheOwnerFieldWithTheLearnerUid(): void {
		$scope = new LearnerSignalScope('alice', 'hermiq');

		$this->assertSame(['learnerUid' => 'alice'], $scope->filtersOn('learnerUid'));
	}//end testFiltersOnTheOwnerFieldWithTheLearnerUid()

	public function testAddsNoFilterWhenTheSchemaHasNoOwnerField(): void {
		$scope = new LearnerSignalScope('alice', 'hermiq');

		$this->assertSame([], $scope->filtersOn(null));
	}//end testAddsNoFilterWhenTheSchemaHasNoOwnerField()

	public function testTwoLearnersGetDifferentFiltersOnTheSameField(): void {
		$alice = (new LearnerSignalScope('alice', 'hermiq'))->filtersOn('owner');
		$bob   = (new LearnerSignalScope('bob', 'hermiq'))->filtersOn('owner');

		$this->assertNotSame($alice, $bob);
		$this->assertSame('bob', $bob['owner']);
	}//end testTwoLearnersGetDifferentFiltersOnTheSameField()

	public function testKeepsTheRegisterItWasBuiltWith(): void {
		$scope = new LearnerSignalScope('alice', 'learning-signals');

		$this->assertSame('learning-signals', $scope->register);
		$this->assertSame('alice', $scope->learnerUid);
	}//end testKeepsTheRegisterItWasBuiltWith()
}//end class

<?php

/**
 * Hermiq FirstOrganisation unit tests (the seed's fallback organisation).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair\Support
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
 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-scope-budget-guardrails-soft-threshold-and-hard-cap
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair\Support;

use OCA\Hermiq\Repair\Support\FirstOrganisation;
use OCA\OpenRegister\Db\Organisation;
use OCA\OpenRegister\Db\OrganisationMapper;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for FirstOrganisation.
 */
class FirstOrganisationTest extends TestCase {

	/**
	 * The first organisation's uuid is used; one row is asked for.
	 *
	 * @return void
	 */
	public function testFirstOrganisationUuid(): void {
		$organisation = new Organisation();
		$organisation->setUuid('org-1');
		$mapper = $this->createMock(OrganisationMapper::class);
		$mapper->expects(self::once())->method('findAll')->with(1)->willReturn([$organisation]);

		self::assertSame('org-1', (new FirstOrganisation(organisationMapper: $mapper))->uuid());
	}//end testFirstOrganisationUuid()

	/**
	 * No organisation, an organisation without uuid, or a failing read gives an empty uuid.
	 *
	 * @return void
	 */
	public function testEmptyWhenNoneOrFailing(): void {
		$mapper = $this->createMock(OrganisationMapper::class);
		$mapper->method('findAll')->willReturnOnConsecutiveCalls([], [new Organisation()], self::throwException(new RuntimeException('db')));
		$first = new FirstOrganisation(organisationMapper: $mapper);

		self::assertSame('', $first->uuid());
		self::assertSame('', $first->uuid());
		self::assertSame('', $first->uuid());
	}//end testEmptyWhenNoneOrFailing()
}//end class

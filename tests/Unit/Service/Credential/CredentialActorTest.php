<?php

/**
 * Hermiq CredentialActorTest.
 *
 * CredentialActor says whether a credential request names a user and an organisation; null and empty values name none.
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

namespace OCA\Hermiq\Tests\Unit\Service\Credential;

use OCA\Hermiq\Service\Credential\CredentialActor;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\Credential\CredentialActor
 */
final class CredentialActorTest extends TestCase {

	public function testANamedUserAndOrganisationAreBothReported(): void {
		$actor = new CredentialActor('alice', 'conduction');

		$this->assertTrue($actor->hasUser());
		$this->assertTrue($actor->hasOrganisation());
	}//end testANamedUserAndOrganisationAreBothReported()

	public function testNullValuesNameNeitherUserNorOrganisation(): void {
		$actor = new CredentialActor(null, null);

		$this->assertFalse($actor->hasUser());
		$this->assertFalse($actor->hasOrganisation());
	}//end testNullValuesNameNeitherUserNorOrganisation()

	public function testEmptyValuesNameNeitherUserNorOrganisation(): void {
		$actor = new CredentialActor('', '');

		$this->assertFalse($actor->hasUser());
		$this->assertFalse($actor->hasOrganisation());
	}//end testEmptyValuesNameNeitherUserNorOrganisation()

	public function testUserAndOrganisationAreReportedSeparately(): void {
		$userOnly = new CredentialActor('alice', null);
		$orgOnly  = new CredentialActor(null, 'conduction');

		$this->assertTrue($userOnly->hasUser());
		$this->assertFalse($userOnly->hasOrganisation());
		$this->assertFalse($orgOnly->hasUser());
		$this->assertTrue($orgOnly->hasOrganisation());
	}//end testUserAndOrganisationAreReportedSeparately()
}//end class

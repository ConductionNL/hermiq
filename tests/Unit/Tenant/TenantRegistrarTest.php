<?php

/**
 * TenantRegistrar binds the manageable-organisations contract to its implementation.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Tenant
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#task-1-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Tenant;

use OCA\Hermiq\Tenant\TenantRegistrar;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The Tenant component's composition-root binding.
 */
#[CoversClass(\OCA\Hermiq\Tenant\TenantRegistrar::class)]
final class TenantRegistrarTest extends TestCase {

	/**
	 * The contract is aliased to the OpenRegister-backed implementation, once.
	 *
	 * @return void
	 */
	public function testTheContractIsAliasedToItsImplementation(): void {
		$context = $this->createMock(IRegistrationContext::class);
		$context->expects($this->once())->method('registerServiceAlias')->with(
			'OCA\Hermiq\Tenant\ManageableOrganisations',
			'OCA\Hermiq\Tenant\OpenRegisterManageableOrganisations'
		);

		(new TenantRegistrar())->register(context: $context);
	}//end testTheContractIsAliasedToItsImplementation()
}//end class

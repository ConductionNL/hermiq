<?php

/**
 * Hermiq DefaultOrganisationLookup unit tests (which organisation the seeded flows belong to).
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

use OCA\Hermiq\Repair\DefaultOrganisationLookup;
use OCA\OpenRegister\Db\Organisation;
use OCA\OpenRegister\Service\OrganisationService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Unit tests for DefaultOrganisationLookup.
 */
class DefaultOrganisationLookupTest extends TestCase {

	/**
	 * The lookup with the given organisation service (null = not resolvable).
	 *
	 * @param OrganisationService|null $organisations The service.
	 * @param LoggerInterface|null     $logger        The logger.
	 *
	 * @return DefaultOrganisationLookup
	 */
	private function lookup(?OrganisationService $organisations, ?LoggerInterface $logger=null): DefaultOrganisationLookup {
		$container = $this->createMock(ContainerInterface::class);
		if ($organisations === null) {
			$container->method('get')->willThrowException(new RuntimeException('no OpenRegister'));
		} else {
			$container->method('get')->with(OrganisationService::class)->willReturn($organisations);
		}

		return new DefaultOrganisationLookup(container: $container, logger: $logger ?? $this->createMock(LoggerInterface::class));
	}//end lookup()

	/**
	 * A configured default organisation is used as-is.
	 *
	 * @return void
	 */
	public function testConfiguredDefaultIsUsed(): void {
		$organisations = $this->createMock(OrganisationService::class);
		$organisations->method('getDefaultOrganisationUuid')->willReturn('org-default');
		$organisations->expects(self::never())->method('ensureDefaultOrganisation');

		self::assertSame('org-default', $this->lookup($organisations)->uuid());
	}//end testConfiguredDefaultIsUsed()

	/**
	 * Without a configured default (empty or throwing) one is ensured.
	 *
	 * @return void
	 */
	public function testMissingDefaultIsEnsured(): void {
		// A real entity: OpenRegister's getUuid() is a magic Entity accessor, which a mock cannot configure.
		$ensured = new Organisation();
		$ensured->setUuid('org-ensured');

		$answers = [
			static fn (): string => '',
			static fn (): string => throw new RuntimeException('not configured'),
		];
		foreach ($answers as $answer) {
			$organisations = $this->createMock(OrganisationService::class);
			$organisations->method('getDefaultOrganisationUuid')->willReturnCallback($answer);
			$organisations->method('ensureDefaultOrganisation')->willReturn($ensured);

			self::assertSame('org-ensured', $this->lookup($organisations)->uuid());
		}
	}//end testMissingDefaultIsEnsured()

	/**
	 * When nothing yields an organisation the lookup answers null and logs why.
	 *
	 * @return void
	 */
	public function testNullWhenNothingYieldsAnOrganisation(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(self::stringContains('no OpenRegister'));
		self::assertNull($this->lookup(null, $logger)->uuid());

		$organisations = $this->createMock(OrganisationService::class);
		$organisations->method('getDefaultOrganisationUuid')->willReturn(null);
		$organisations->method('ensureDefaultOrganisation')->willThrowException(new RuntimeException('db gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(self::stringContains('Could not ensure a default organisation: db gone'));
		self::assertNull($this->lookup($organisations, $logger)->uuid());
	}//end testNullWhenNothingYieldsAnOrganisation()
}//end class

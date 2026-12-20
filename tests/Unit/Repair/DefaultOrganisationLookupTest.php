<?php

/**
 * Unit tests for DefaultOrganisationLookup.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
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
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The default organisation the flow seed writes under.
 */
final class DefaultOrganisationLookupTest extends TestCase {

	/**
	 * The lookup over a container that serves the given organisation service.
	 *
	 * @param OrganisationService|null $organisations The service, or null when the container cannot serve it.
	 *
	 * @return DefaultOrganisationLookup
	 */
	private function lookup(?OrganisationService $organisations): DefaultOrganisationLookup {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		if ($organisations === null) {
			$container->method('get')->willThrowException(new RuntimeException(message: 'OpenRegister is off'));
		} else {
			$container->method('get')->willReturn($organisations);
		}

		return new DefaultOrganisationLookup(container: $container, logger: new NullLogger());
	}//end lookup()

	/**
	 * An organisation with the given uuid.
	 *
	 * @param string|null $uuid The uuid.
	 *
	 * @return Organisation
	 */
	private static function organisation(?string $uuid): Organisation {
		$organisation = new Organisation();
		$organisation->setUuid($uuid);
		return $organisation;
	}//end organisation()

	/**
	 * A configured default is used as is; nothing is created.
	 *
	 * @return void
	 */
	public function testTheConfiguredDefaultIsUsed(): void {
		$organisations = $this->createMock(originalClassName: OrganisationService::class);
		$organisations->method('getDefaultOrganisationUuid')->willReturn('org-1');
		$organisations->expects($this->never())->method('ensureDefaultOrganisation');

		$this->assertSame(expected: 'org-1', actual: $this->lookup(organisations: $organisations)->uuid());
	}//end testTheConfiguredDefaultIsUsed()

	/**
	 * Without a configured default, or when reading it fails, one is ensured.
	 *
	 * @return void
	 */
	public function testWithoutAConfiguredDefaultOneIsEnsured(): void {
		$empty = $this->createMock(originalClassName: OrganisationService::class);
		$empty->method('getDefaultOrganisationUuid')->willReturn('');
		$empty->method('ensureDefaultOrganisation')->willReturn(self::organisation(uuid: 'org-2'));
		$this->assertSame(expected: 'org-2', actual: $this->lookup(organisations: $empty)->uuid());

		$failing = $this->createMock(originalClassName: OrganisationService::class);
		$failing->method('getDefaultOrganisationUuid')->willThrowException(new RuntimeException(message: 'not set'));
		$failing->method('ensureDefaultOrganisation')->willReturn(self::organisation(uuid: 'org-3'));
		$this->assertSame(expected: 'org-3', actual: $this->lookup(organisations: $failing)->uuid());
	}//end testWithoutAConfiguredDefaultOneIsEnsured()

	/**
	 * No service, an organisation without a uuid, or a failing ensure resolves to null.
	 *
	 * @return void
	 */
	public function testNothingResolvableIsNull(): void {
		$this->assertNull(actual: $this->lookup(organisations: null)->uuid());

		$blank = $this->createMock(originalClassName: OrganisationService::class);
		$blank->method('getDefaultOrganisationUuid')->willReturn(null);
		$blank->method('ensureDefaultOrganisation')->willReturn(self::organisation(uuid: ''));
		$this->assertNull(actual: $this->lookup(organisations: $blank)->uuid());

		$failing = $this->createMock(originalClassName: OrganisationService::class);
		$failing->method('getDefaultOrganisationUuid')->willReturn(null);
		$failing->method('ensureDefaultOrganisation')->willThrowException(new RuntimeException(message: 'no database'));
		$this->assertNull(actual: $this->lookup(organisations: $failing)->uuid());
	}//end testNothingResolvableIsNull()
}//end class

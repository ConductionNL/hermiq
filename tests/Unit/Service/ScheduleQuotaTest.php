<?php

/**
 * ScheduleQuota unit tests.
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

use OCA\Hermiq\Repair\Support\RegisterScopedSchema;
use OCA\Hermiq\Service\ScheduleQuota;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The schedule cap and count come from OpenRegister's quota service, or null.
 */
class ScheduleQuotaTest extends TestCase {

	/**
	 * A session for one user.
	 *
	 * @return IUserSession The session.
	 */
	private function session(): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('anna');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
	}//end session()

	/**
	 * A container holding the given services.
	 *
	 * @param array<string, object> $services Service id to instance.
	 *
	 * @return ContainerInterface The container.
	 */
	private function container(array $services): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(static fn (string $id): bool => isset($services[$id]));
		$container->method('get')->willReturnCallback(static fn (string $id): object => ($services[$id] ?? throw new \RuntimeException('No service ' . $id)));
		return $container;
	}//end container()

	/**
	 * A schema-id resolver answering one id.
	 *
	 * @return RegisterScopedSchema The resolver.
	 */
	private function schemas(): RegisterScopedSchema {
		$schemas = $this->createMock(RegisterScopedSchema::class);
		$schemas->method('idFor')->willReturn('42');
		return $schemas;
	}//end schemas()

	/**
	 * The organisation's count and the declared cap are returned.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-organisation-agent-and-schedule-quotas
	 */
	public function testReadsTheOrganisationsCountAndTheDeclaredCap(): void {
		$schema = new Schema();
		$register = new Register();
		$register->setId(7);

		$organisations = $this->createMock(OrganisationMapper::class);
		$organisations->method('getActiveOrganisationWithFallback')->willReturn('org-1');
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn($register);

		$quota = new class {
			public array $counted = [];

			public function limitFor(Schema $schema): ?int {
				return 100;
			}

			public function count(int $registerId, Schema $schema, string $organisationUuid): int {
				$this->counted = [$registerId, $organisationUuid];
				return 12;
			}
		};

		$service = new ScheduleQuota(
			$this->container(
				[
					'OCA\OpenRegister\Service\Quota\ObjectQuotaServiceInterface' => $quota,
					'OCA\OpenRegister\Db\OrganisationMapper' => $organisations,
					'OCA\OpenRegister\Db\SchemaMapper' => $schemaMapper,
					'OCA\OpenRegister\Db\RegisterMapper' => $registerMapper,
				]
			),
			$this->schemas(),
			$this->session(),
			$this->createMock(LoggerInterface::class), $this->appManager()
		);

		$this->assertSame(['count' => 12, 'limit' => 100], $service->status());
		$this->assertSame([7, 'org-1'], $quota->counted);
	}//end testReadsTheOrganisationsCountAndTheDeclaredCap()

	/**
	 * An OpenRegister without the quota service answers null, so the app setting stays.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-organisation-agent-and-schedule-quotas
	 */
	public function testAnOlderOpenRegisterAnswersNull(): void {
		$service = new ScheduleQuota(
			$this->container([]),
			$this->schemas(),
			$this->session(),
			$this->createMock(LoggerInterface::class), $this->appManager()
		);

		$this->assertNull($service->status());
	}//end testAnOlderOpenRegisterAnswersNull()
	/**
	 * No signed-in user, no organisation, or a schema without a cap answers null.
	 *
	 * @return void
	 */
	public function testNoUserNoOrganisationOrNoCapAnswersNull(): void {
		$noUser = $this->createMock(IUserSession::class);
		$noUser->method('getUser')->willReturn(null);
		$this->assertNull((new ScheduleQuota($this->container([]), $this->schemas(), $noUser, $this->createMock(LoggerInterface::class), $this->appManager()))->status());

		$noOrganisation = $this->createMock(OrganisationMapper::class);
		$noOrganisation->method('getActiveOrganisationWithFallback')->willReturn(null);
		$service = new ScheduleQuota(
			$this->container(['OCA\OpenRegister\Db\OrganisationMapper' => $noOrganisation]),
			$this->schemas(),
			$this->session(),
			$this->createMock(LoggerInterface::class), $this->appManager()
		);
		$this->assertNull($service->status());

		$organisations = $this->createMock(OrganisationMapper::class);
		$organisations->method('getActiveOrganisationWithFallback')->willReturn('org-1');
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn(new Schema());
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects($this->never())->method('find');
		$uncapped = new class {
			public function limitFor(Schema $schema): ?int {
				return null;
			}
		};
		$service = new ScheduleQuota(
			$this->container(
				[
					'OCA\OpenRegister\Service\Quota\ObjectQuotaServiceInterface' => $uncapped,
					'OCA\OpenRegister\Db\OrganisationMapper' => $organisations,
					'OCA\OpenRegister\Db\SchemaMapper' => $schemaMapper,
					'OCA\OpenRegister\Db\RegisterMapper' => $registerMapper,
				]
			),
			$this->schemas(),
			$this->session(),
			$this->createMock(LoggerInterface::class), $this->appManager()
		);
		$this->assertNull($service->status());
	}//end testNoUserNoOrganisationOrNoCapAnswersNull()

	/**
	 * An app manager that reports OpenRegister as installed.
	 *
	 * @return IAppManager The app manager.
	 */
	private function appManager(): IAppManager {
		$manager = $this->createMock(IAppManager::class);
		$manager->method('isInstalled')->willReturn(true);

		return $manager;
	}//end appManager()

	/**
	 * Without OpenRegister installed the quota is null and OpenRegister is never reached.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-organisation-agent-and-schedule-quotas
	 */
	public function testWithoutOpenRegisterInstalledAnswersNull(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$manager = $this->createMock(IAppManager::class);
		$manager->method('isInstalled')->willReturn(false);
		$service = new ScheduleQuota(
			$container,
			$this->schemas(),
			$this->session(),
			$this->createMock(LoggerInterface::class),
			$manager
		);

		$this->assertNull($service->status());
	}//end testWithoutOpenRegisterInstalledAnswersNull()
}//end class

<?php

/**
 * The settings surface: who may write, how a re-import is triggered, and what happens
 * when OpenRegister is missing (settings-management).
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Controller
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/settings-management/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\SettingsController;
use OCA\Hermiq\Service\SettingsService;
use OCA\Hermiq\Kernel\Contracts\SettingsServiceInterface;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * Tests for the settings write gate, the re-import route and the OpenRegister probe.
 */
class SettingsManagementTest extends TestCase {


	/**
	 * A settings service over the given app manager and logger.
	 *
	 * @param IAppManager     $apps   The app manager.
	 * @param LoggerInterface $logger The logger.
	 *
	 * @return SettingsService
	 */
	private function service(IAppManager $apps, LoggerInterface $logger): SettingsService {
		return new SettingsService(
			appConfig: $this->createMock(IAppConfig::class),
			appManager: $apps,
			container: $this->createMock(ContainerInterface::class),
			groupManager: $this->createMock(IGroupManager::class),
			userSession: $this->createMock(IUserSession::class),
			logger: $logger
		);

	}//end service()


	/**
	 * Writing settings is left to Nextcloud's admin gate: the write route declares the
	 * admin-setting attribute and never opts out of the admin requirement.
	 *
	 * @spec openspec/specs/settings-management/spec.md#non-admin-tries-to-update
	 *
	 * @return void
	 */
	public function testTheWriteRoutesAreAdminGatedByTheFramework(): void {
		$create = new ReflectionMethod(SettingsController::class, 'create');
		$load   = new ReflectionMethod(SettingsController::class, 'load');

		$this->assertCount(1, $create->getAttributes(AuthorizedAdminSetting::class));
		$this->assertSame([], $create->getAttributes(NoAdminRequired::class));
		$this->assertStringNotContainsString('@NoAdminRequired', (string)$create->getDocComment());
		$this->assertSame([], $load->getAttributes(NoAdminRequired::class));
		$this->assertStringNotContainsString('@NoAdminRequired', (string)$load->getDocComment());

	}//end testTheWriteRoutesAreAdminGatedByTheFramework()


	/**
	 * The re-import route forces a fresh import and answers its result with 200.
	 *
	 * @spec openspec/specs/settings-management/spec.md#admin-triggers-re-import-while-openregister-is-available
	 *
	 * @return void
	 */
	public function testTheReImportForcesALoadAndAnswersItsResult(): void {
		$result   = ['success' => true, 'registerId' => 'reg-1', 'schemaIds' => ['agent' => 'sch-1']];
		$settings = $this->createMock(SettingsServiceInterface::class);
		$settings->expects($this->once())->method('loadConfiguration')->with(true)->willReturn($result);

		$response = (new SettingsController(
			request: $this->createMock(IRequest::class),
			settingsService: $settings,
			logger: $this->createMock(LoggerInterface::class)
		))->load();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame($result, $response->getData());

	}//end testTheReImportForcesALoadAndAnswersItsResult()


	/**
	 * Without OpenRegister a load warns on the server and answers only the generic message.
	 *
	 * @spec openspec/specs/settings-management/spec.md#admin-triggers-re-import-but-openregister-is-missing
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterALoadWarnsAndSaysOnlyThat(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isInstalled')->with('openregister')->willReturn(false);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		$this->assertSame(
			['success' => false, 'message' => 'OpenRegister is not installed or enabled.'],
			$this->service(apps: $apps, logger: $logger)->loadConfiguration(force: true)
		);

	}//end testWithoutOpenRegisterALoadWarnsAndSaysOnlyThat()


	/**
	 * The availability probe is the app manager's answer for openregister, nothing more.
	 *
	 * @spec openspec/specs/settings-management/spec.md#probe-openregister-availability
	 *
	 * @return void
	 */
	public function testTheProbeFollowsTheAppManager(): void {
		foreach ([true, false] as $installed) {
			$apps = $this->createMock(IAppManager::class);
			$apps->expects($this->once())->method('isInstalled')->with('openregister')->willReturn($installed);

			$this->assertSame($installed, $this->service(apps: $apps, logger: $this->createMock(LoggerInterface::class))->isOpenRegisterAvailable());
		}

	}//end testTheProbeFollowsTheAppManager()
}//end class

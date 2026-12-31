<?php

/**
 * Coverage tests for OpenRegisterAutoloader: an enabled OpenRegister whose app
 * folder has no lib/ is not wired.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\AppInfo
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\AppInfo;

use OCA\Hermiq\AppInfo\OpenRegisterAutoloader;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An OpenRegister app path without sources.
 */
#[CoversClass(\OCA\Hermiq\AppInfo\OpenRegisterAutoloader::class)]
class OpenRegisterAutoloaderCoverageTest extends TestCase {

	/**
	 * Start and end unregistered.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		OpenRegisterAutoloader::unregister();
		parent::tearDown();
	}//end tearDown()

	public function testAnAppFolderWithoutLibIsNotRegistered(): void {
		OpenRegisterAutoloader::unregister();
		$empty = sys_get_temp_dir() . '/hermiq-or-empty-' . bin2hex(random_bytes(4));
		mkdir($empty);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForAnyone')->willReturn(true);
		$appManager->expects($this->once())->method('getAppPath')->with('openregister')->willReturn($empty . '/');

		try {
			$this->assertFalse(OpenRegisterAutoloader::register(appManager: $appManager));
		} finally {
			rmdir($empty);
		}
	}//end testAnAppFolderWithoutLibIsNotRegistered()
}//end class

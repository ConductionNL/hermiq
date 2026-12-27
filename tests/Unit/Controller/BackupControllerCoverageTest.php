<?php

/**
 * Coverage tests for BackupController: a backup folder that cannot be read answers a logged 500.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\BackupController;
use OCA\Hermiq\Service\Backup\BackupFiles;
use OCA\Hermiq\Service\Backup\BackupSettings;
use OCA\Hermiq\Service\Backup\BackupSettingsStore;
use OCA\Hermiq\Service\Backup\RestorePlanner;
use OCP\BackgroundJob\IJobList;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure path of listing the backups.
 */
#[CoversClass(\OCA\Hermiq\Controller\BackupController::class)]
#[UsesClass(\OCA\Hermiq\Service\Backup\BackupSettings::class)]
class BackupControllerCoverageTest extends TestCase {

	public function testAnUnreadableBackupFolderIsALogged500(): void {
		$settings = $this->createMock(BackupSettingsStore::class);
		$settings->method('get')->willReturn(new BackupSettings());
		$files = $this->createMock(BackupFiles::class);
		$files->method('list')->willThrowException(new RuntimeException('folder gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'[BackupController] The backup folder could not be read',
			['exception' => 'folder gone', 'app' => 'hermiq']
		);

		$controller = new BackupController(
			$this->createMock(IRequest::class),
			$settings,
			$files,
			$this->createMock(RestorePlanner::class),
			$this->createMock(IJobList::class),
			$this->createMock(IUserSession::class),
			$logger
		);
		$response = $controller->files();

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'The backup folder could not be read.'], $response->getData());
	}//end testAnUnreadableBackupFolderIsALogged500()
}//end class

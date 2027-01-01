<?php

/**
 * Coverage tests for BackupSettingsController: a failing save answers a logged 500.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller\Settings;

use OCA\Hermiq\Controller\Settings\BackupSettingsController;
use OCA\Hermiq\Service\Backup\BackupNowQueue;
use OCA\Hermiq\Service\Backup\BackupSettingsStore;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure path of saving the backup settings.
 */
#[CoversClass(\OCA\Hermiq\Controller\Settings\BackupSettingsController::class)]
#[UsesClass(\OCA\Hermiq\Service\Backup\BackupSettings::class)]
class BackupSettingsControllerCoverageTest extends TestCase {

	public function testAFailingSaveIsALogged500(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn(['enabled' => true, 'folder' => 'Back-ups', 'hour' => 3, 'keep' => 7]);
		$store = $this->createMock(BackupSettingsStore::class);
		$store->method('save')->willThrowException(new RuntimeException('disk full'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'[BackupSettingsController] Failed to save the backup settings',
			$this->callback(static fn (array $context): bool => $context['error'] === 'disk full')
		);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$response = (new BackupSettingsController($request, $store, $this->createMock(BackupNowQueue::class), $session, $logger))->update();

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Failed to save the backup settings'], $response->getData());
	}//end testAFailingSaveIsALogged500()
}//end class

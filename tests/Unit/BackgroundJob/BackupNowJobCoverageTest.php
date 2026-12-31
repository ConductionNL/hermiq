<?php

/**
 * Coverage tests for BackupNowJob: a backup on request that fails is logged, not thrown.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\BackgroundJob;

use OCA\Hermiq\BackgroundJob\BackupNowJob;
use OCA\Hermiq\Service\Backup\BackupSettings;
use OCA\Hermiq\Service\Backup\BackupSettingsStore;
use OCA\Hermiq\Service\Backup\BackupWriter;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Failure path of a backup on request.
 */
#[CoversClass(\OCA\Hermiq\BackgroundJob\BackupNowJob::class)]
#[UsesClass(\OCA\Hermiq\Service\Backup\BackupSettings::class)]
class BackupNowJobCoverageTest extends TestCase {

	public function testAFailingBackupIsLoggedNotThrown(): void {
		$settings = $this->createMock(BackupSettingsStore::class);
		$settings->method('get')->willReturn(new BackupSettings());
		$writer = $this->createMock(BackupWriter::class);
		$writer->method('backUp')->willThrowException(new RuntimeException('disk full'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('info');
		$logger->expects($this->once())->method('error')->with(
			'Hermiq backup on request failed: disk full',
			$this->callback(static fn (array $context): bool => $context['app'] === 'hermiq' && $context['exception'] instanceof RuntimeException)
		);

		$job = new BackupNowJob($this->createMock(ITimeFactory::class), $settings, $writer, $logger);
		(new ReflectionMethod(BackupNowJob::class, 'run'))->invoke($job, null);
	}//end testAFailingBackupIsLoggedNotThrown()
}//end class

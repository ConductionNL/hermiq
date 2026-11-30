<?php

/**
 * Unit tests for KeyVaultSettingsController.
 *
 * The admin read behind the Key vault card's "Used by" column: the usage as the service reports it, and a logged
 * 500 when it fails.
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

use OCA\Hermiq\Controller\Settings\KeyVaultSettingsController;
use OCA\Hermiq\Service\Credential\KeyVaultUsage;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * An admin reads where each key is used.
 */
#[CoversClass(KeyVaultSettingsController::class)]
final class KeyVaultSettingsControllerTest extends TestCase {

	/**
	 * The usage is answered as the service describes it.
	 *
	 * @return void
	 */
	public function testUsageAnswersTheServiceReport(): void {
		$report = ['usage' => ['key-a' => ['instance' => ['openai'], 'agents' => 3]]];
		$usage = $this->createMock(originalClassName: KeyVaultUsage::class);
		$usage->method('describe')->willReturn($report);

		$controller = new KeyVaultSettingsController(
			request: $this->createMock(originalClassName: IRequest::class),
			usage: $usage,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

		$response = $controller->usage();
		self::assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		self::assertSame(expected: $report, actual: $response->getData());
	}//end testUsageAnswersTheServiceReport()

	/**
	 * A failure is logged and answered as a 500 without the exception text.
	 *
	 * @return void
	 */
	public function testAFailureIsALogged500(): void {
		$usage = $this->createMock(originalClassName: KeyVaultUsage::class);
		$usage->method('describe')->willThrowException(new RuntimeException('secret detail'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects(self::once())->method('error');

		$controller = new KeyVaultSettingsController(
			request: $this->createMock(originalClassName: IRequest::class),
			usage: $usage,
			logger: $logger
		);

		$response = $controller->usage();
		self::assertSame(expected: Http::STATUS_INTERNAL_SERVER_ERROR, actual: $response->getStatus());
		self::assertSame(expected: ['error' => 'Failed to read where the keys are used'], actual: $response->getData());
	}//end testAFailureIsALogged500()
}//end class

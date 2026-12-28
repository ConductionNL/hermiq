<?php

/**
 * Coverage tests for TraceExportSettingsController: a failing read or save answers a logged 500 that does not leak the cause.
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

use OCA\Hermiq\Controller\Settings\TraceExportSettingsController;
use OCA\Hermiq\Service\TraceExport\TraceExportSettings;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure paths of the trace-export settings routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\Settings\TraceExportSettingsController::class)]
class TraceExportSettingsControllerCoverageTest extends TestCase {

	public function testAFailingReadIsALogged500(): void {
		$settings = $this->createMock(TraceExportSettings::class);
		$settings->method('get')->willThrowException(new RuntimeException('db secret'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'[TraceExportSettingsController] Failed to read the trace export settings',
			['error' => 'db secret']
		);

		$response = (new TraceExportSettingsController($this->createMock(IRequest::class), $settings, $logger))->get();

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Failed to read the trace export settings'], $response->getData());
	}//end testAFailingReadIsALogged500()

	public function testAFailingSaveIsALogged500(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key): mixed => ($key === 'enabled' ? true : null));
		$settings = $this->createMock(TraceExportSettings::class);
		$settings->expects($this->once())->method('save')->with(['enabled' => true])->willThrowException(new RuntimeException('db secret'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'[TraceExportSettingsController] Failed to save the trace export settings',
			['error' => 'db secret']
		);

		$response = (new TraceExportSettingsController($request, $settings, $logger))->update();

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Failed to save the trace export settings'], $response->getData());
	}//end testAFailingSaveIsALogged500()
}//end class

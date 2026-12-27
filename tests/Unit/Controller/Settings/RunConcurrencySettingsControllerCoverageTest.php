<?php

/**
 * Coverage tests for RunConcurrencySettingsController: a failing read answers a logged 500.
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

use OCA\Hermiq\Controller\Settings\RunConcurrencySettingsController;
use OCA\Hermiq\Service\Run\RunConcurrencySettings;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure path of reading the run limits.
 */
#[CoversClass(\OCA\Hermiq\Controller\Settings\RunConcurrencySettingsController::class)]
class RunConcurrencySettingsControllerCoverageTest extends TestCase {

	public function testAFailingReadIsALogged500(): void {
		$settings = $this->createMock(RunConcurrencySettings::class);
		$settings->method('limits')->willThrowException(new RuntimeException('config gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'[RunConcurrencySettingsController] Failed to read the run limits',
			$this->callback(static fn (array $context): bool => $context['error'] === 'config gone')
		);

		$response = (new RunConcurrencySettingsController($this->createMock(IRequest::class), $settings, $logger))->get();

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Failed to read the run limits'], $response->getData());
	}//end testAFailingReadIsALogged500()
}//end class

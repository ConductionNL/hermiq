<?php

/**
 * Coverage tests for SpeechVoiceSettingsController: a failing save answers a logged 500.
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

use OCA\Hermiq\Controller\Settings\SpeechVoiceSettingsController;
use OCA\Hermiq\Service\Speech\SpeechVoiceMap;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure path of saving the voice map.
 */
#[CoversClass(\OCA\Hermiq\Controller\Settings\SpeechVoiceSettingsController::class)]
class SpeechVoiceSettingsControllerCoverageTest extends TestCase {

	public function testAFailingSaveIsALogged500(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturn(['nl' => 'voice-1']);
		$voices = $this->createMock(SpeechVoiceMap::class);
		$voices->expects($this->once())->method('save')->with(['nl' => 'voice-1'])->willThrowException(new RuntimeException('config gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'[SpeechVoiceSettingsController] Failed to save the voice map',
			$this->callback(static fn (array $context): bool => $context['error'] === 'config gone')
		);

		$response = (new SpeechVoiceSettingsController($request, $voices, $logger))->update();

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Failed to save the voice map'], $response->getData());
	}//end testAFailingSaveIsALogged500()
}//end class

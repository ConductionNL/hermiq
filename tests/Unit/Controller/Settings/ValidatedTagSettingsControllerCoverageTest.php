<?php

/**
 * Coverage tests for ValidatedTagSettingsController: a tag name that is not text
 * is handed to the settings as an empty name, which the settings refuse.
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

use InvalidArgumentException;
use OCA\Hermiq\Controller\Settings\ValidatedTagSettingsController;
use OCA\Hermiq\Kernel\Contracts\ValidatedTagSettingsInterface;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A non-text tag name on create.
 */
#[CoversClass(\OCA\Hermiq\Controller\Settings\ValidatedTagSettingsController::class)]
class ValidatedTagSettingsControllerCoverageTest extends TestCase {

	public function testANonTextNameIsHandedOnAsEmpty(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, $default = null) => ($key === 'name' ? ['x'] : $default));
		$settings = $this->createMock(ValidatedTagSettingsInterface::class);
		$settings->expects($this->once())->method('create')->with('', [])
			->willThrowException(new InvalidArgumentException('A tag needs a name.'));

		$response = (new ValidatedTagSettingsController($request, $settings, new NullLogger()))->create();

		$this->assertSame(422, $response->getStatus());
		$this->assertSame(['error' => 'A tag needs a name.'], $response->getData());
	}//end testANonTextNameIsHandedOnAsEmpty()
}//end class

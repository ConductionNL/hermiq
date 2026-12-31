<?php

/**
 * Coverage tests for FormFillController's request validation and availability
 * probe: malformed fields and options are refused with a 400 naming the path,
 * numeric options are read as text, an empty language falls back to Dutch, and
 * an availability probe that throws reads as unavailable.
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

use OCA\Hermiq\Controller\FormFillController;
use OCA\Hermiq\Kernel\Contracts\FormFillEngineInterface;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Validation and availability coverage for the form-fill routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\FormFillController::class)]
class FormFillControllerCoverageTest extends TestCase {

	private FormFillEngineInterface&MockObject $engine;
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->engine = $this->createMock(FormFillEngineInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The controller for alice with the given request parameters.
	 *
	 * @param array<string, mixed> $params The parameters.
	 *
	 * @return FormFillController
	 */
	private function controller(array $params = []): FormFillController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => (array_key_exists($key, $params) === true ? $params[$key] : $default)
		);

		return new FormFillController(request: $request, userSession: $session, engine: $this->engine, logger: $this->logger);
	}//end controller()

	public function testAnAvailabilityProbeThatThrowsReadsAsUnavailable(): void {
		$this->engine->method('isAvailable')->willThrowException(new RuntimeException('no provider'));
		$this->logger->expects($this->once())->method('warning')->with('Hermiq form-fill availability failed: no provider');

		$response = $this->controller()->available();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['available' => false], $response->getData());
	}//end testAnAvailabilityProbeThatThrowsReadsAsUnavailable()

	/**
	 * Malformed fields, each with the error that names it.
	 *
	 * @return array<string, array{0: array<int, mixed>, 1: string}>
	 */
	public static function malformedFields(): array {
		return [
			'not an object' => [['naam'], 'fields[0] must be an object with key, label and type'],
			'options not a list' => [[['key' => 'kleur', 'options' => 'rood']], 'fields[0].options must be a list of at most 100 options'],
			'empty label' => [[['key' => 'naam', 'label' => "  \n "]], 'fields[0].label must be 1 to 200 characters'],
		];
	}//end malformedFields()

	/**
	 * A malformed field is a 400 naming its path, and nothing is filled.
	 *
	 * @param array<int, mixed> $fields The posted fields.
	 * @param string            $error  The expected error.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('malformedFields')]
	public function testAMalformedFieldIsRefused(array $fields, string $error): void {
		$this->engine->expects($this->never())->method('fill');

		$response = $this->controller(['text' => 'Jan woont in Utrecht', 'fields' => $fields])->fill();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame(['error' => $error], $response->getData());
	}//end testAMalformedFieldIsRefused()

	public function testNumericOptionsAreTextAndAnEmptyLanguageIsDutch(): void {
		$this->engine->expects($this->once())->method('fill')->with(
			'Leeftijd 42',
			[['key' => 'leeftijd', 'label' => 'leeftijd', 'type' => 'number', 'options' => ['42', '4.5', 'onbekend']]],
			'nl',
			'alice'
		)->willReturn(['values' => []]);

		$response = $this->controller(
			[
				'text' => 'Leeftijd 42',
				'fields' => [['key' => 'leeftijd', 'type' => 'number', 'options' => [42, 4.5, ['value' => 'onbekend']]]],
				'language' => '',
			]
		)->fill();

		$this->assertSame(200, $response->getStatus());
	}//end testNumericOptionsAreTextAndAnEmptyLanguageIsDutch()
}//end class

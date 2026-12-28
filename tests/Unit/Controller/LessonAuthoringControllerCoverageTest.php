<?php

/**
 * Coverage tests for LessonAuthoringController's defaults: an explicit null lesson
 * text drafts without one, and a null or empty language or reading level falls
 * back to the default.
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

use OCA\Hermiq\Controller\LessonAuthoringController;
use OCA\Hermiq\Kernel\Contracts\LessonAuthoringEngineInterface;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Default handling of the lesson-authoring request fields.
 */
#[CoversClass(\OCA\Hermiq\Controller\LessonAuthoringController::class)]
class LessonAuthoringControllerCoverageTest extends TestCase {

	private LessonAuthoringEngineInterface&MockObject $engine;

	/**
	 * The controller for alice over the given parameters (null values are sent as null).
	 *
	 * @param array<string, mixed> $params The parameters.
	 *
	 * @return LessonAuthoringController
	 */
	private function controller(array $params): LessonAuthoringController {
		$this->engine = $this->createMock(LessonAuthoringEngineInterface::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => (array_key_exists($key, $params) === true ? $params[$key] : $default)
		);

		return new LessonAuthoringController($request, $session, $this->engine, $this->createMock(LoggerInterface::class));
	}//end controller()

	public function testAnOutlineWithANullTextAndLanguageUsesTheDefaults(): void {
		$controller = $this->controller(['goalTitles' => ['Herken phishing'], 'lessonText' => null, 'language' => null]);
		$this->engine->expects($this->once())->method('draftOutline')
			->with(['Herken phishing'], '', 'nl', 'alice')
			->willReturn(['outline' => []]);

		$this->assertSame(['outline' => []], $controller->outline()->getData());
	}//end testAnOutlineWithANullTextAndLanguageUsesTheDefaults()

	public function testSimplifyingWithAnEmptyLevelUsesTheDefaultLevel(): void {
		$controller = $this->controller(['lessonText' => 'Een les over phishing.', 'readingLevel' => '']);
		$this->engine->expects($this->once())->method('simplify')
			->with('Een les over phishing.', 'B1', 'alice')
			->willReturn(['text' => 'x']);

		$this->assertSame(['text' => 'x'], $controller->simplify()->getData());
	}//end testSimplifyingWithAnEmptyLevelUsesTheDefaultLevel()
}//end class

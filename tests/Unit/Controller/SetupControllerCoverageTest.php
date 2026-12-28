<?php

/**
 * Coverage tests for SetupController: a tested LLM marks setup completed at the
 * current version, a save without a dataset skips the dataset check, and an
 * unknown action is a 404 that names it.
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

use OCA\Hermiq\Controller\SetupController;
use OCA\Hermiq\Kernel\Contracts\DemoDataServiceInterface;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Completion, dataset-less save and unknown-action coverage for the setup wizard.
 */
#[CoversClass(\OCA\Hermiq\Controller\SetupController::class)]
class SetupControllerCoverageTest extends TestCase {

	private IAppConfig&MockObject $appConfig;
	private DemoDataServiceInterface&MockObject $demoData;

	/**
	 * Fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->demoData = $this->createMock(DemoDataServiceInterface::class);
	}//end setUp()

	/**
	 * The controller over the given request parameters.
	 *
	 * @param array<string, mixed> $params The parameters.
	 *
	 * @return SetupController
	 */
	private function controller(array $params = []): SetupController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);
		$request->method('getParam')->willReturnCallback(static fn (string $key, $default = null) => ($params[$key] ?? $default));

		return new SetupController(
			$request,
			$this->createMock(IClientService::class),
			$this->appConfig,
			$this->createMock(LoggerInterface::class),
			$this->demoData
		);
	}//end controller()

	public function testATestedLlmMarksSetupCompletedAtTheCurrentVersion(): void {
		$this->appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === 'setup_llm_tested' ? '1' : $default)
		);
		$this->demoData->method('listChoices')->willReturn([]);
		$this->appConfig->expects($this->once())->method('setValueString')->with('hermiq', 'setup_completed_version', '1');

		$data = $this->controller()->status()->getData();

		$this->assertTrue($data['completed']);
		$this->assertSame(1, $data['version']);
	}//end testATestedLlmMarksSetupCompletedAtTheCurrentVersion()

	public function testASaveWithoutADatasetSkipsTheDatasetCheck(): void {
		$this->demoData->expects($this->never())->method('listChoices');

		$response = $this->controller(['unrelated' => 'x'])->saveConfig();

		$this->assertSame(['success' => true], $response->getData());
	}//end testASaveWithoutADatasetSkipsTheDatasetCheck()

	public function testAnUnknownActionIsNotFound(): void {
		$response = $this->controller()->runAction('reboot');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['success' => false, 'message' => 'Unknown setup action: reboot'], $response->getData());
	}//end testAnUnknownActionIsNotFound()
}//end class

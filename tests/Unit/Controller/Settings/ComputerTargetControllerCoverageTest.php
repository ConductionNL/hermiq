<?php

/**
 * Coverage tests for ComputerTargetController: listing, updating and deleting a computer target.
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

use OCA\Hermiq\Controller\Settings\ComputerTargetController;
use OCA\Hermiq\Service\ComputerUse\ComputerTargetService;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The list, update and delete routes for computer targets.
 */
#[CoversClass(\OCA\Hermiq\Controller\Settings\ComputerTargetController::class)]
class ComputerTargetControllerCoverageTest extends TestCase {

	public function testTheListAnswersEveryTarget(): void {
		$targets = $this->createMock(ComputerTargetService::class);
		$targets->method('list')->willReturn([['id' => 'pc-1']]);

		$response = (new ComputerTargetController($this->createMock(IRequest::class), $targets))->index();

		$this->assertSame(['results' => [['id' => 'pc-1']]], $response->getData());
	}//end testTheListAnswersEveryTarget()

	public function testAnUpdateSavesTheParamsUnderTheId(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn(['name' => 'Desk']);
		$targets = $this->createMock(ComputerTargetService::class);
		$targets->expects($this->once())->method('save')->with(['name' => 'Desk'], 'pc-1')->willReturn(['id' => 'pc-1', 'name' => 'Desk']);

		$response = (new ComputerTargetController($request, $targets))->update('pc-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['id' => 'pc-1', 'name' => 'Desk'], $response->getData());
	}//end testAnUpdateSavesTheParamsUnderTheId()

	public function testADeleteRemovesTheTargetAndNamesIt(): void {
		$targets = $this->createMock(ComputerTargetService::class);
		$targets->expects($this->once())->method('delete')->with('pc-1');

		$response = (new ComputerTargetController($this->createMock(IRequest::class), $targets))->destroy('pc-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['deleted' => 'pc-1'], $response->getData());
	}//end testADeleteRemovesTheTargetAndNamesIt()
}//end class

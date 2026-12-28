<?php

/**
 * Coverage tests for RunHistoryController's replay: anonymous callers are 401,
 * an unknown run is 404, and a replay that fails is a logged 500.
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

use OCA\Hermiq\Controller\RunHistoryController;
use OCA\Hermiq\Kernel\Contracts\RunHistoryServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Replay refusals and failure.
 */
#[CoversClass(\OCA\Hermiq\Controller\RunHistoryController::class)]
class RunHistoryControllerCoverageTest extends TestCase {

	private RunHistoryServiceInterface&MockObject $history;
	private ScheduleServiceInterface&MockObject $schedules;
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->history = $this->createMock(RunHistoryServiceInterface::class);
		$this->schedules = $this->createMock(ScheduleServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The controller for alice (owner of sched-1), or for nobody.
	 *
	 * @param bool $signedIn Whether alice is signed in.
	 *
	 * @return RunHistoryController
	 */
	private function controller(bool $signedIn = true): RunHistoryController {
		$schedule = new ObjectEntity();
		$schedule->setUuid('sched-1');
		$schedule->setOwner('alice');
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturn($schedule);
		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($signedIn === true) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('alice');
		}

		$session->method('getUser')->willReturn($user);
		return new RunHistoryController($this->createMock(IRequest::class), $objects, $session, $this->history, $this->schedules, $this->logger);
	}//end controller()

	public function testAnAnonymousReplayIs401(): void {
		$this->history->expects($this->never())->method('getRunTrace');

		$this->assertSame(401, $this->controller(false)->replay('sched-1', 'run-1')->getStatus());
	}//end testAnAnonymousReplayIs401()

	public function testReplayingAnUnknownRunIsNotFound(): void {
		$this->history->method('getRunTrace')->willReturn(null);
		$this->schedules->expects($this->never())->method('replayRun');

		$response = $this->controller()->replay('sched-1', 'run-9');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Run not found'], $response->getData());
	}//end testReplayingAnUnknownRunIsNotFound()

	public function testAFailingReplayIsALogged500(): void {
		$this->history->method('getRunTrace')->willReturn(['prompt' => 'Summarise the inbox']);
		$this->schedules->method('replayRun')->willThrowException(new RuntimeException('engine gone'));
		$this->logger->expects($this->once())->method('error')->with('Hermiq replay failed: engine gone', $this->arrayHasKey('exception'));

		$response = $this->controller()->replay('sched-1', 'run-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Could not replay this run'], $response->getData());
	}//end testAFailingReplayIsALogged500()
}//end class

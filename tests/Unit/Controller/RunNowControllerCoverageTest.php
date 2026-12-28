<?php

/**
 * Coverage tests for RunNowController's failure paths: a run or dry-run that
 * throws answers a logged 500 carrying the reason, and an anonymous dry-run is 401.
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

use OCA\Hermiq\Controller\RunNowController;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure-path coverage for run-now and dry-run.
 */
#[CoversClass(\OCA\Hermiq\Controller\RunNowController::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\OwnedSchedule::class)]
class RunNowControllerCoverageTest extends TestCase {

	private ObjectService&MockObject $objectService;
	private ScheduleServiceInterface&MockObject $schedules;
	private LoggerInterface&MockObject $logger;

	/**
	 * Alice owns sched-1.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$schedule = new ObjectEntity();
		$schedule->setUuid('sched-1');
		$schedule->setOwner('alice');
		$schedule->setObject([]);
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('find')->willReturn($schedule);
		$this->schedules = $this->createMock(ScheduleServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The controller for the given caller.
	 *
	 * @param string|null $uid The signed-in user, or null.
	 *
	 * @return RunNowController
	 */
	private function controller(?string $uid): RunNowController {
		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);
		return new RunNowController(
			$this->createMock(IRequest::class),
			$this->objectService,
			$session,
			$this->schedules,
			$this->logger
		);
	}//end controller()

	public function testAFailingRunIsALogged500WithTheReason(): void {
		$this->schedules->method('runNow')->willThrowException(new RuntimeException('engine gone'));
		$this->logger->expects($this->once())->method('error')
			->with('Hermiq run-now failed: engine gone', $this->arrayHasKey('exception'));

		$response = $this->controller('alice')->run('sched-1');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'Run failed', 'message' => 'engine gone'], $response->getData());
	}//end testAFailingRunIsALogged500WithTheReason()

	public function testAnAnonymousDryRunIs401(): void {
		$this->schedules->expects($this->never())->method('dryRunNow');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->dryRun('sched-1')->getStatus());
	}//end testAnAnonymousDryRunIs401()

	public function testAFailingDryRunIsALogged500WithTheReason(): void {
		$this->schedules->method('dryRunNow')->willThrowException(new RuntimeException('engine gone'));
		$this->logger->expects($this->once())->method('error')
			->with('Hermiq dry-run failed: engine gone', $this->arrayHasKey('exception'));

		$response = $this->controller('alice')->dryRun('sched-1');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'Dry-run failed', 'message' => 'engine gone'], $response->getData());
	}//end testAFailingDryRunIsALogged500WithTheReason()
}//end class

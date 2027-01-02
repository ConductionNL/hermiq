<?php

/**
 * Unit tests for AnalyticsController (run-analytics).
 *
 * Covers both read endpoints: `index` (the dashboard metrics) and `runs` (the
 * cross-agent run list). For each — 401 unauthenticated, 200 happy path, 500 on
 * service failure — plus the parameter handling `runs` owns: an empty `agentId` or
 * `status` means "no filter" rather than a filter on the empty string, and `limit`
 * is clamped rather than trusted.
 *
 * The clamp is the one worth a test of its own. `limit` arrives from a query string,
 * and an unbounded one turns a paged list endpoint into a way to pull every audit row
 * the caller can see in a single request.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\AnalyticsController;
use OCA\Hermiq\Service\AgentAccessService;
use OCA\Hermiq\Service\AnalyticsService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IGroupManager;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for the run-analytics AnalyticsController.
 *
 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
 */
class AnalyticsControllerTest extends TestCase {

	/**
	 * A session with the given (or no) user.
	 *
	 * @param string|null $uid The UID, or null for unauthenticated.
	 *
	 * @return IUserSession
	 */
	private function session(?string $uid): IUserSession {
		$session = $this->createMock(IUserSession::class);
		if ($uid === null) {
			$session->method('getUser')->willReturn(null);
			return $session;
		}

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$session->method('getUser')->willReturn($user);
		return $session;
	}//end session()

	/**
	 * Build the controller with a given service and session.
	 *
	 * @param AnalyticsService $service The analytics service (usually a mock).
	 * @param string|null      $uid     The caller's UID, or null for unauthenticated.
	 *
	 * @return AnalyticsController
	 */
	private function controller(AnalyticsService $service, ?string $uid, ?ObjectEntity $agent = null): AnalyticsController {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturn($agent);

		return new AnalyticsController(
			$this->createMock(IRequest::class),
			$service,
			$this->session($uid),
			$this->createMock(LoggerInterface::class),
			new AgentAccessService($objects, $this->createMock(LoggerInterface::class), $this->createMock(IGroupManager::class))
		);
	}//end controller()

	/**
	 * An unauthenticated caller gets 401 from the metrics endpoint.
	 *
	 * @return void
	 */
	public function testIndexRefusesAnUnauthenticatedCaller(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->expects($this->never())->method('computeAnalytics');

		$response = $this->controller($service, null)->index();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}//end testIndexRefusesAnUnauthenticatedCaller()

	/**
	 * An unauthenticated caller gets 401 from the run list, and the service is never
	 * reached — the guard is before the read, not inside it.
	 *
	 * @return void
	 */
	public function testRunsRefusesAnUnauthenticatedCaller(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->expects($this->never())->method('listRuns');

		$response = $this->controller($service, null)->runs();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}//end testRunsRefusesAnUnauthenticatedCaller()

	/**
	 * The metrics endpoint returns the service's payload unchanged.
	 *
	 * @return void
	 */
	public function testIndexReturnsTheMetrics(): void {
		$payload = ['totalRuns' => 3, 'successRate' => 66.7];

		$service = $this->createMock(AnalyticsService::class);
		$service->method('computeAnalytics')->willReturn($payload);

		$response = $this->controller($service, 'admin')->index();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($payload, $response->getData());
	}//end testIndexReturnsTheMetrics()

	/**
	 * The run list returns the service's page unchanged.
	 *
	 * @return void
	 */
	public function testRunsReturnsThePage(): void {
		$payload = [
			'results' => [['id' => 'run-1', 'status' => 'ok']],
			'total' => 1,
			'limit' => 50,
			'offset' => 0,
		];

		$service = $this->createMock(AnalyticsService::class);
		$service->method('listRuns')->willReturn($payload);

		$response = $this->controller($service, 'admin')->runs();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($payload, $response->getData());
	}//end testRunsReturnsThePage()

	/**
	 * An empty agentId or status means NO filter, not a filter on the empty string.
	 *
	 * Passing '' straight through would match no run at all and render an empty list
	 * that looks exactly like "this agent has never run".
	 *
	 * @return void
	 */
	public function testRunsTreatsEmptyFiltersAsAbsent(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->expects($this->once())
			->method('listRuns')
			->with(null, null, 50, 0)
			->willReturn(['results' => [], 'total' => 0, 'limit' => 50, 'offset' => 0]);

		$response = $this->controller($service, 'admin')->runs(agentId: '', status: '');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testRunsTreatsEmptyFiltersAsAbsent()

	/**
	 * A supplied agentId and status reach the service as given.
	 *
	 * @return void
	 */
	public function testRunsPassesSuppliedFiltersThrough(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->expects($this->once())
			->method('listRuns')
			->with('agent-uuid', 'error', 50, 0)
			->willReturn(['results' => [], 'total' => 0, 'limit' => 50, 'offset' => 0]);

		$this->controller($service, 'admin')->runs(agentId: 'agent-uuid', status: 'error');
	}//end testRunsPassesSuppliedFiltersThrough()

	/**
	 * A `schedule` param reaches the service, so the `?schedule=` links narrow the list on the server.
	 *
	 * @return void
	 */
	public function testRunsPassesTheScheduleThrough(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->expects($this->once())
			->method('listRuns')
			->with(null, null, 50, 0, 'schedule-uuid')
			->willReturn(['results' => [], 'total' => 0, 'limit' => 50, 'offset' => 0]);

		$this->controller($service, 'admin')->runs(schedule: 'schedule-uuid');
	}//end testRunsPassesTheScheduleThrough()

	/**
	 * `limit` is clamped to a maximum, and a nonsensical `limit`/`offset` cannot
	 * reach the service.
	 *
	 * @return void
	 */
	public function testRunsClampsPaging(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->expects($this->once())
			->method('listRuns')
			->with(null, null, 200, 0)
			->willReturn(['results' => [], 'total' => 0, 'limit' => 200, 'offset' => 0]);

		$this->controller($service, 'admin')->runs(limit: 100000, offset: -5);
	}//end testRunsClampsPaging()

	/**
	 * A service failure is a 500 with a message, not an escaped exception.
	 *
	 * `runs` is a `#[NoAdminRequired]` route, so an uncaught throw would surface a
	 * framework stack trace to any authenticated caller.
	 *
	 * @return void
	 */
	public function testRunsReportsAServiceFailureAsFiveHundred(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->method('listRuns')->willThrowException(new RuntimeException('boom'));

		$response = $this->controller($service, 'admin')->runs();

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertArrayHasKey('error', $response->getData());
	}//end testRunsReportsAServiceFailureAsFiveHundred()

	/**
	 * The same for the metrics endpoint.
	 *
	 * @return void
	 */
	public function testIndexReportsAServiceFailureAsFiveHundred(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->method('computeAnalytics')->willThrowException(new RuntimeException('boom'));

		$response = $this->controller($service, 'admin')->index();

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertArrayHasKey('error', $response->getData());
	}//end testIndexReportsAServiceFailureAsFiveHundred()
	/**
	 * Two visible runs come back as the service compared them.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-a-person-can-compare-any-two-runs-they-may-see-req-rcmp-001
	 */
	public function testCompareReturnsBothRunsAndTheComparison(): void {
		$payload = [
			'left' => ['id' => 'run-a'],
			'right' => ['id' => 'run-b'],
			'sameAgent' => true,
			'comparison' => ['steps' => [], 'differences' => 0, 'summaryChanged' => false],
		];

		$service = $this->createMock(AnalyticsService::class);
		$service->expects($this->once())->method('compareRuns')
			->with('run-a', 'run-b')->willReturn($payload);

		$response = $this->controller($service, 'admin')->compare(left: 'run-a', right: 'run-b');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($payload, $response->getData());
	}//end testCompareReturnsBothRunsAndTheComparison()

	/**
	 * A side the caller may not see is 404, and the answer names only which side.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-a-person-can-compare-any-two-runs-they-may-see-req-rcmp-001
	 */
	public function testCompareAnswersAnInvisibleSideWithNotFound(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->method('compareRuns')->willReturn(
			['left' => ['id' => 'run-a'], 'right' => null, 'sameAgent' => false, 'comparison' => null]
		);

		$response = $this->controller($service, 'admin')->compare(left: 'run-a', right: 'run-private');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['error' => 'Run not found', 'missing' => ['right']], $response->getData());
	}//end testCompareAnswersAnInvisibleSideWithNotFound()

	/**
	 * An unauthenticated caller never reaches the comparison.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-a-person-can-compare-any-two-runs-they-may-see-req-rcmp-001
	 */
	public function testCompareRefusesAnUnauthenticatedCaller(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->expects($this->never())->method('compareRuns');

		$response = $this->controller($service, null)->compare(left: 'a', right: 'b');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}//end testCompareRefusesAnUnauthenticatedCaller()

	/**
	 * An Agent owned by alice.
	 *
	 * @param bool $isPrivate Whether the agent is private.
	 *
	 * @return ObjectEntity
	 */
	private function agent(bool $isPrivate): ObjectEntity {
		$e = new ObjectEntity();
		$e->setUuid('agent-1');
		$e->setOwner('alice');
		$e->setObject(['isPrivate' => $isPrivate, 'invitedUsers' => []]);
		return $e;
	}//end agent()

	/**
	 * Someone who may read the agent gets its low ratings.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-analytics/spec.md#requirement-an-agent-owner-reads-the-latest-low-ratings-req-fbstat-002
	 */
	public function testLowRatingsForSomeoneWhoMayReadTheAgent(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->expects($this->exactly(2))->method('latestLowRatings')->with('agent-1')
			->willReturn([['comment' => 'Gave the old opening hours', 'date' => '2026-09-20T10:00:00+00:00', 'conversationId' => 'c']]);

		$owner = $this->controller($service, 'alice', $this->agent(true))->lowRatings('agent-1');
		$this->assertSame(Http::STATUS_OK, $owner->getStatus());
		$this->assertSame('Gave the old opening hours', $owner->getData()['results'][0]['comment']);

		$shared = $this->controller($service, 'bob', $this->agent(false))->lowRatings('agent-1');
		$this->assertSame(Http::STATUS_OK, $shared->getStatus());
	}//end testLowRatingsForSomeoneWhoMayReadTheAgent()

	/**
	 * A private agent the caller may not read, or no agent at all: 404, and the
	 * ratings are never read.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-analytics/spec.md#requirement-an-agent-owner-reads-the-latest-low-ratings-req-fbstat-002
	 */
	public function testLowRatingsAreRefusedWithoutReadAccess(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->expects($this->never())->method('latestLowRatings');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller($service, 'mallory', $this->agent(true))->lowRatings('agent-1')->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller($service, 'mallory', null)->lowRatings('agent-1')->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller($service, null, $this->agent(false))->lowRatings('agent-1')->getStatus());
	}//end testLowRatingsAreRefusedWithoutReadAccess()
	/**
	 * One visible run is answered with its row; a run the caller may not see is 404.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-a-person-can-compare-any-two-runs-they-may-see-req-rcmp-001
	 */
	public function testRunAnswersOneVisibleRunAndNotFoundOtherwise(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->method('findRun')->willReturnCallback(
			static fn (string $runId): ?array => $runId === 'run-a' ? ['id' => 'run-a', 'steps' => []] : null
		);
		$controller = $this->controller($service, 'admin');

		$found = $controller->run(id: 'run-a');
		$this->assertSame(Http::STATUS_OK, $found->getStatus());
		$this->assertSame(['id' => 'run-a', 'steps' => []], $found->getData());

		$missing = $controller->run(id: 'run-private');
		$this->assertSame(Http::STATUS_NOT_FOUND, $missing->getStatus());
		$this->assertSame(['error' => 'Run not found'], $missing->getData());
	}//end testRunAnswersOneVisibleRunAndNotFoundOtherwise()

	/**
	 * An unauthenticated caller never reaches the run read.
	 *
	 * @return void
	 */
	public function testRunRefusesAnUnauthenticatedCaller(): void {
		$service = $this->createMock(AnalyticsService::class);
		$service->expects($this->never())->method('findRun');

		$response = $this->controller($service, null)->run(id: 'run-a');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}//end testRunRefusesAnUnauthenticatedCaller()
}//end class

<?php

/**
 * Coverage tests for ApprovalController's failure and edge paths.
 *
 * A decision that fails in the service answers a logged 500; a machine-run
 * approval that was not approved, or whose pre-authorisation fails, carries an
 * empty `preauthorisedUntil`; a non-numeric click coordinate is reported as null.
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

use OCA\Hermiq\Controller\ApprovalController;
use OCA\Hermiq\Kernel\Contracts\ApprovalServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ComputerUseServiceInterface;
use OCA\Hermiq\Mcp\ComputerToolDescriptors;
use OCA\Hermiq\Service\Approval\ApprovalInbox;
use OCA\Hermiq\Service\Approval\ApprovalScreen;
use OCA\OpenRegister\Db\ObjectEntity;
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
 * Failure-path coverage for the approval inbox controller.
 */
#[CoversClass(\OCA\Hermiq\Controller\ApprovalController::class)]
#[UsesClass(\OCA\Hermiq\Service\Approval\ApprovalScreen::class)]
class ApprovalControllerCoverageTest extends TestCase {

	private ApprovalServiceInterface&MockObject $service;
	private ApprovalInbox&MockObject $inbox;
	private LoggerInterface&MockObject $logger;
	private IRequest&MockObject $request;
	private IUserSession&MockObject $session;
	private ComputerUseServiceInterface&MockObject $computerUse;

	/**
	 * A signed-in reviewer of a pending approval.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->service = $this->createMock(ApprovalServiceInterface::class);
		$this->inbox = $this->createMock(ApprovalInbox::class);
		$this->inbox->method('isReviewer')->willReturn(true);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->request = $this->createMock(IRequest::class);
		$this->computerUse = $this->createMock(ComputerUseServiceInterface::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('reviewer');
		$this->session = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn($user);
	}//end setUp()

	/**
	 * The controller under test.
	 *
	 * @return ApprovalController
	 */
	private function controller(): ApprovalController {
		return new ApprovalController(
			$this->request,
			$this->service,
			$this->session,
			$this->logger,
			$this->inbox,
			new ApprovalScreen($this->computerUse)
		);
	}//end controller()

	/**
	 * Load the given approval for every lookup.
	 *
	 * @param array<string, mixed> $data The approval object data.
	 *
	 * @return ObjectEntity
	 */
	private function pending(array $data = []): ObjectEntity {
		$approval = new ObjectEntity();
		$approval->setUuid('appr-1');
		$approval->setObject(array_merge(['status' => 'pending'], $data));
		$this->service->method('loadApproval')->willReturn($approval);
		return $approval;
	}//end pending()

	/**
	 * Expect one logged error containing the fragment.
	 *
	 * @param string $fragment Text the message must contain.
	 *
	 * @return void
	 */
	private function expectLoggedError(string $fragment): void {
		$this->logger->expects($this->once())->method('error')
			->with($this->stringContains($fragment), $this->arrayHasKey('exception'));
	}//end expectLoggedError()

	public function testIndexUnauthenticatedIs401(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$this->session = $session;
		$this->inbox->expects($this->never())->method('listPendingForReviewer');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller()->index()->getStatus());
	}//end testIndexUnauthenticatedIs401()

	public function testIndexFailureIs500(): void {
		$this->inbox->method('listPendingForReviewer')->willThrowException(new RuntimeException('db down'));
		$this->expectLoggedError('approval inbox read failed: db down');

		$response = $this->controller()->index();

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Could not load approvals', $response->getData()['error']);
	}//end testIndexFailureIs500()

	public function testAScreenshotReportsANonNumericCoordinateAsNull(): void {
		$this->pending(['toolId' => ComputerToolDescriptors::ACTION_IDS[0], 'toolArguments' => ['target' => 'pc-1', 'x' => 'left', 'y' => '12']]);
		$this->computerUse->method('invoke')->willReturn(['image' => 'b64', 'width' => 10, 'height' => 20]);

		$data = $this->controller()->screenshot('appr-1')->getData();

		$this->assertNull($data['x']);
		$this->assertSame(12, $data['y']);
		$this->assertSame('image/png', $data['mimeType']);
	}//end testAScreenshotReportsANonNumericCoordinateAsNull()

	public function testAMachineRunApprovalThatDidNotApproveCarriesNoPreauthorisation(): void {
		$this->pending();
		$this->service->method('approve')->willReturn(['status' => 'pending', 'ran' => false]);
		$this->service->expects($this->never())->method('preauthoriseComputerRun');

		$response = $this->controller()->approve('appr-1', ApprovalController::SCOPE_MACHINE_RUN);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('', $response->getData()['preauthorisedUntil']);
		$this->assertSame('pending', $response->getData()['status']);
	}//end testAMachineRunApprovalThatDidNotApproveCarriesNoPreauthorisation()

	public function testAFailedMachineRunPreauthorisationIsLoggedAndLeftEmpty(): void {
		$this->pending();
		$this->service->method('approve')->willReturn(['status' => 'approved', 'ran' => true]);
		$this->service->method('preauthoriseComputerRun')->willThrowException(new RuntimeException('no machine'));
		$this->expectLoggedError('machine-run pre-authorisation failed: no machine');

		$response = $this->controller()->approve('appr-1', ApprovalController::SCOPE_MACHINE_RUN);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('', $response->getData()['preauthorisedUntil']);
		$this->assertTrue($response->getData()['ran']);
	}//end testAFailedMachineRunPreauthorisationIsLoggedAndLeftEmpty()

	public function testAFailedApprovalIs500(): void {
		$this->pending();
		$this->service->method('approve')->willThrowException(new RuntimeException('boom'));
		$this->expectLoggedError('approval approve failed: boom');

		$response = $this->controller()->approve('appr-1');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Approve failed', $response->getData()['error']);
	}//end testAFailedApprovalIs500()

	public function testAFailedDenialIs500(): void {
		$this->pending();
		$this->service->method('deny')->willThrowException(new RuntimeException('boom'));
		$this->expectLoggedError('approval deny failed: boom');

		$response = $this->controller()->deny('appr-1');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Deny failed', $response->getData()['error']);
	}//end testAFailedDenialIs500()

	public function testAFailedAnswerIs500(): void {
		$this->pending();
		$this->request->method('getParam')->willReturn('yes');
		$this->service->method('answerQuestion')->willThrowException(new RuntimeException('boom'));
		$this->expectLoggedError('approval answer failed: boom');

		$response = $this->controller()->answer('appr-1');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Answer failed', $response->getData()['error']);
	}//end testAFailedAnswerIs500()

	public function testReleasingAnUnknownApprovalIs404(): void {
		$this->service->method('loadApproval')->willReturn(null);
		$this->service->expects($this->never())->method('releaseDraft');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->release('appr-1')->getStatus());
	}//end testReleasingAnUnknownApprovalIs404()

	public function testAFailedReleaseIs500(): void {
		$this->pending();
		$this->request->method('getParam')->willReturn(['subject' => 'x']);
		$this->service->method('releaseDraft')->willThrowException(new RuntimeException('smtp down'));
		$this->expectLoggedError('draft release failed: smtp down');

		$response = $this->controller()->release('appr-1');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Release failed', $response->getData()['error']);
	}//end testAFailedReleaseIs500()
}//end class

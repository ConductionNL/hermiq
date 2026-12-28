<?php

/**
 * Coverage tests for AiFeatureController's failure paths.
 *
 * Every governance endpoint rethrows an unknown OpenRegister object (so the API
 * middleware answers 404) and turns any other failure into a logged 500; bind and
 * withdraw also answer 404 for a feature that disappears mid-request.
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

use OCA\Hermiq\Controller\AiFeatureController;
use OCA\Hermiq\Kernel\Contracts\ActionAuthServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AiFeatureBindingServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AiFeatureServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AlgoritmekaderMapperInterface;
use OCA\Hermiq\Kernel\Contracts\PublicationGatewayInterface;
use OCA\Hermiq\Service\AiFeature\FeatureProviderResolver;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Db\DoesNotExistException;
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
 * Failure-path coverage for the AI-feature governance controller.
 */
#[CoversClass(\OCA\Hermiq\Controller\AiFeatureController::class)]
#[UsesClass(\OCA\Hermiq\Controller\ActionGate::class)]
class AiFeatureControllerCoverageTest extends TestCase {

	private AiFeatureServiceInterface&MockObject $service;
	private AiFeatureBindingServiceInterface&MockObject $binding;
	private PublicationGatewayInterface&MockObject $gateway;
	private LoggerInterface&MockObject $logger;
	private IRequest&MockObject $request;

	/**
	 * Fresh collaborator mocks per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->service = $this->createMock(AiFeatureServiceInterface::class);
		$this->binding = $this->createMock(AiFeatureBindingServiceInterface::class);
		$this->gateway = $this->createMock(PublicationGatewayInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->request = $this->createMock(IRequest::class);
	}//end setUp()

	/**
	 * Build the controller for an authenticated (or anonymous) caller with every action allowed.
	 *
	 * @param bool $signedIn Whether a user is signed in.
	 *
	 * @return AiFeatureController
	 */
	private function controller(bool $signedIn = true): AiFeatureController {
		$session = $this->createMock(IUserSession::class);
		if ($signedIn === true) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('admin');
			$session->method('getUser')->willReturn($user);
		} else {
			$session->method('getUser')->willReturn(null);
		}

		return new AiFeatureController(
			$this->request,
			$this->service,
			$this->createMock(ActionAuthServiceInterface::class),
			$session,
			$this->logger,
			$this->createMock(AlgoritmekaderMapperInterface::class),
			$this->gateway,
			$this->binding,
			$this->createMock(FeatureProviderResolver::class)
		);
	}//end controller()

	/**
	 * The logger expects exactly one error containing the given fragment.
	 *
	 * @param string $fragment Text the log message must contain.
	 *
	 * @return void
	 */
	private function expectLoggedError(string $fragment): void {
		$this->logger->expects($this->once())->method('error')
			->with($this->stringContains($fragment), $this->arrayHasKey('exception'));
	}//end expectLoggedError()

	/**
	 * A feature entity.
	 *
	 * @param array<string, mixed> $data Object data.
	 *
	 * @return ObjectEntity
	 */
	private function feature(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('feat-1');
		$entity->setObject($data);
		return $entity;
	}//end feature()

	public function testIndexRethrowsUnknownObject(): void {
		$this->service->method('listFeatures')->willThrowException(new DoesNotExistException('gone'));
		$this->expectException(DoesNotExistException::class);
		$this->controller()->index();
	}//end testIndexRethrowsUnknownObject()

	public function testIndexFailureIs500(): void {
		$this->service->method('listFeatures')->willThrowException(new RuntimeException('db down'));
		$this->expectLoggedError('AI-feature list failed: db down');
		$response = $this->controller()->index();
		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Could not load AI features', $response->getData()['error']);
	}//end testIndexFailureIs500()

	public function testAcknowledgeRethrowsUnknownObject(): void {
		$this->service->method('acknowledge')->willThrowException(new DoesNotExistException('gone'));
		$this->expectException(DoesNotExistException::class);
		$this->controller()->acknowledge('slug');
	}//end testAcknowledgeRethrowsUnknownObject()

	public function testAcknowledgeFailureIs500(): void {
		$this->service->method('acknowledge')->willThrowException(new RuntimeException('boom'));
		$this->expectLoggedError('acknowledge failed: boom');
		$response = $this->controller()->acknowledge('slug');
		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Acknowledge failed', $response->getData()['error']);
	}//end testAcknowledgeFailureIs500()

	public function testBindPassesTrimmedParamsAndShapesTheFeature(): void {
		$this->request->method('getParam')->willReturnMap(
			[
				['provider', null, '  ollama  '],
				['model', null, 'llama3'],
				['requiredResidency', null, 42],
			]
		);
		$this->binding->expects($this->once())->method('bind')
			->with('feat-1', 'ollama', 'llama3', null)
			->willReturn($this->feature(['slug' => 's', 'provider' => 'ollama']));

		$response = $this->controller()->bind('feat-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('ollama', $response->getData()['provider']);
		$this->assertSame('feat-1', $response->getData()['uuid']);
	}//end testBindPassesTrimmedParamsAndShapesTheFeature()

	public function testBindMissingFeatureIs404(): void {
		$this->binding->method('bind')->willReturn(null);
		$response = $this->controller()->bind('feat-1');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('AI feature not found', $response->getData()['error']);
	}//end testBindMissingFeatureIs404()

	public function testBindRethrowsUnknownObject(): void {
		$this->binding->method('bind')->willThrowException(new DoesNotExistException('gone'));
		$this->expectException(DoesNotExistException::class);
		$this->controller()->bind('feat-1');
	}//end testBindRethrowsUnknownObject()

	public function testBindFailureIs500(): void {
		$this->binding->method('bind')->willThrowException(new RuntimeException('boom'));
		$this->expectLoggedError('bind failed: boom');
		$response = $this->controller()->bind('feat-1');
		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Binding failed', $response->getData()['error']);
	}//end testBindFailureIs500()

	public function testResidencyOverviewUnauthenticatedIs401(): void {
		$this->binding->expects($this->never())->method('overview');
		$response = $this->controller(false)->residencyOverview();
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}//end testResidencyOverviewUnauthenticatedIs401()

	public function testResidencyOverviewRethrowsUnknownObject(): void {
		$this->binding->method('overview')->willThrowException(new DoesNotExistException('gone'));
		$this->expectException(DoesNotExistException::class);
		$this->controller()->residencyOverview();
	}//end testResidencyOverviewRethrowsUnknownObject()

	public function testResidencyOverviewFailureIs500(): void {
		$this->binding->method('overview')->willThrowException(new RuntimeException('boom'));
		$this->expectLoggedError('residency overview failed: boom');
		$response = $this->controller()->residencyOverview();
		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Could not load the AI feature residency overview', $response->getData()['error']);
	}//end testResidencyOverviewFailureIs500()

	public function testPublishRethrowsUnknownObject(): void {
		$this->service->method('getFeature')->willThrowException(new DoesNotExistException('gone'));
		$this->expectException(DoesNotExistException::class);
		$this->controller()->publishToAlgoritmeregister('feat-1');
	}//end testPublishRethrowsUnknownObject()

	public function testWithdrawMissingFeatureIs404(): void {
		$this->service->method('getFeature')->willReturn(null);
		$this->gateway->expects($this->never())->method('withdraw');
		$response = $this->controller()->withdrawFromAlgoritmeregister('feat-1');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testWithdrawMissingFeatureIs404()

	public function testWithdrawNotStampedIs404(): void {
		$this->service->method('getFeature')->willReturn($this->feature(['algoritmeregisterRef' => 'ref-9']));
		$this->gateway->expects($this->once())->method('withdraw')->with('ref-9');
		$this->service->method('recordWithdrawal')->willReturn(null);
		$response = $this->controller()->withdrawFromAlgoritmeregister('feat-1');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testWithdrawNotStampedIs404()

	public function testWithdrawRethrowsUnknownObject(): void {
		$this->service->method('getFeature')->willThrowException(new DoesNotExistException('gone'));
		$this->expectException(DoesNotExistException::class);
		$this->controller()->withdrawFromAlgoritmeregister('feat-1');
	}//end testWithdrawRethrowsUnknownObject()

	public function testWithdrawFailureIs500(): void {
		$this->service->method('getFeature')->willThrowException(new RuntimeException('boom'));
		$this->expectLoggedError('withdraw failed: boom');
		$response = $this->controller()->withdrawFromAlgoritmeregister('feat-1');
		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Withdraw failed', $response->getData()['error']);
	}//end testWithdrawFailureIs500()

	public function testEnableRethrowsUnknownObject(): void {
		$this->service->method('enable')->willThrowException(new DoesNotExistException('gone'));
		$this->expectException(DoesNotExistException::class);
		$this->controller()->enable('feat-1');
	}//end testEnableRethrowsUnknownObject()

	public function testDisableFailureIs500(): void {
		$this->service->method('disable')->willThrowException(new RuntimeException('boom'));
		$this->expectLoggedError('transition failed: boom');
		$response = $this->controller()->disable('feat-1');
		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Transition failed', $response->getData()['error']);
	}//end testDisableFailureIs500()
}//end class
